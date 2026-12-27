<?php
/**
 * Makes a temporary user and its link.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Links;

use Performant\TemporaryLogin\Locale\LocaleChoice;
use Performant\TemporaryLogin\Log\UseLog;
use Performant\TemporaryLogin\Roles\RoleGuard;
use Performant\TemporaryLogin\Token\TokenService;
use WP_Error;
use WP_User;

/**
 * Validates a create request, then makes the role-less user, the hashed link row and finally the role.
 * The URL is returned to the caller once; it is never stored, logged or put in an error (SPEC §6.3).
 */
final class LinkFactory {

	private const MAX_NAME     = 250;
	private const MAX_PATH     = 255;
	private const EMAIL_DOMAIN = 'temporary-login.invalid';

	/**
	 * Repository.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $repo;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository|null $repo Repository; a default one when null.
	 */
	public function __construct( ?LinkRepository $repo = null ) {
		$this->repo = $repo ?? new LinkRepository();
	}

	/**
	 * Create a link.
	 *
	 * @param WP_User       $creator Who makes the link.
	 * @param CreateRequest $request The input.
	 * @return array{link_id:int,user_id:int,url:string}|WP_Error
	 */
	public function create( WP_User $creator, CreateRequest $request ): array|WP_Error {
		$name  = sanitize_text_field( $request->name );
		$error = $this->validate( $creator, $request, $name );
		if ( $error ) {
			return $error;
		}
		return $this->make( $creator, $request, $name );
	}

	/**
	 * Run the checks in order; the first failure wins.
	 *
	 * @param WP_User       $creator Creator.
	 * @param CreateRequest $request Input.
	 * @param string        $name    Sanitised name.
	 * @return WP_Error|null
	 */
	private function validate( WP_User $creator, CreateRequest $request, string $name ): ?WP_Error {
		if ( ! user_can( $creator, 'create_users' ) || ! user_can( $creator, 'promote_users' )
			|| get_user_meta( $creator->ID, LinkRepository::USER_META, true ) ) {
			return new WP_Error( 'perftl_forbidden', __( 'You are not allowed to create temporary logins.', 'performant-temporary-login' ) );
		}
		if ( '' === $name ) {
			return new WP_Error( 'perftl_name_empty', __( 'Enter a name for the temporary user.', 'performant-temporary-login' ) );
		}
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return new WP_Error( 'perftl_name_long', __( 'The name is too long (250 characters at most).', 'performant-temporary-login' ) );
		}
		if ( ! RoleGuard::is_allowed( $creator, $request->role ) ) {
			$names = wp_roles()->role_names;
			$label = translate_user_role( $names[ $request->role ] ?? $request->role );
			/* translators: %s: role name */
			return new WP_Error( 'perftl_role', sprintf( __( "You can't create a link for the %s role: it has capabilities your account doesn't have.", 'performant-temporary-login' ), $label ) );
		}
		if ( RoleGuard::needs_confirmation( $request->role ) && ! $request->administrator_confirmed ) {
			return new WP_Error( 'perftl_admin_confirm', __( 'Tick the box to confirm a link with the Administrator role.', 'performant-temporary-login' ) );
		}
		if ( $request->expiry_seconds < HOUR_IN_SECONDS || $request->expiry_seconds > self::max_expiry() ) {
			return new WP_Error( 'perftl_expiry', __( 'Choose an expiry from 1 hour up to the longest allowed.', 'performant-temporary-login' ) );
		}
		if ( 0 !== $request->uses && 1 !== $request->uses ) {
			return new WP_Error( 'perftl_uses', __( 'Choose once, or until it expires.', 'performant-temporary-login' ) );
		}
		if ( ! $this->redirect_ok( $request->redirect_path, $creator ) ) {
			return new WP_Error( 'perftl_redirect', __( 'The redirect must be a path on this site, such as /wp-admin/.', 'performant-temporary-login' ) );
		}
		$locale = LocaleChoice::resolve( $request->locale );
		return is_wp_error( $locale ) ? $locale : null;
	}

	/**
	 * Longest expiry in seconds: 14 days, lowered by PERFTL_MAX_EXPIRY_DAYS (1 to 13), never raised.
	 */
	private static function max_expiry(): int {
		$days = 14;
		if ( defined( 'PERFTL_MAX_EXPIRY_DAYS' ) && is_int( PERFTL_MAX_EXPIRY_DAYS )
			&& PERFTL_MAX_EXPIRY_DAYS >= 1 && PERFTL_MAX_EXPIRY_DAYS <= 13 ) {
			$days = PERFTL_MAX_EXPIRY_DAYS;
		}
		return $days * DAY_IN_SECONDS;
	}

	/**
	 * Whether a redirect path is empty or a same-site path under an allowed prefix.
	 *
	 * @param string  $path    Path.
	 * @param WP_User $creator Creator.
	 */
	private function redirect_ok( string $path, WP_User $creator ): bool {
		if ( '' === $path ) {
			return true;
		}
		if ( strlen( $path ) > self::MAX_PATH || '/' !== $path[0] || str_starts_with( $path, '//' )
			|| str_contains( $path, '\\' ) || 1 === preg_match( '/[\x00-\x1f\x7f]/', $path )
			|| 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $path ) ) {
			return false;
		}
		if ( '' === wp_validate_redirect( home_url( $path ), '' ) ) {
			return false;
		}
		$prefixes = apply_filters( 'perftl_redirect_paths', array( '/' ), $creator );
		foreach ( is_array( $prefixes ) ? $prefixes : array() as $prefix ) {
			if ( is_string( $prefix ) && '' !== $prefix && str_starts_with( $path, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make the user, the row and the role; undo everything on failure.
	 *
	 * @param WP_User       $creator Creator.
	 * @param CreateRequest $request Input.
	 * @param string        $name    Sanitised name.
	 * @return array{link_id:int,user_id:int,url:string}|WP_Error
	 */
	private function make( WP_User $creator, CreateRequest $request, string $name ): array|WP_Error {
		$user_id = $this->insert_user( $name, LocaleChoice::SITE_DEFAULT === $request->locale ? '' : $request->locale );
		if ( 0 === $user_id ) {
			return $this->failed();
		}

		$now     = time();
		$link_id = $this->repo->insert(
			array(
				'user_id'       => $user_id,
				'creator_id'    => $creator->ID,
				'role'          => $request->role,
				'token_hash'    => '',
				'created_at'    => $now,
				'expires_at'    => $now + $request->expiry_seconds,
				'uses_allowed'  => $request->uses,
				'redirect_path' => $request->redirect_path,
			)
		);
		if ( 0 === $link_id ) {
			return $this->undo( $user_id, 0 );
		}

		$secret = TokenService::new_secret();
		if ( ! $this->repo->set_token_hash( $link_id, TokenService::hash( $secret ) )
			|| ! add_user_meta( $user_id, LinkRepository::USER_META, $link_id, true ) ) {
			return $this->undo( $user_id, $link_id );
		}
		( new WP_User( $user_id ) )->set_role( $request->role );
		UseLog::write( UseLog::CREATE, $link_id, $creator->ID, UseLog::is_web_request() );

		return array(
			'link_id' => $link_id,
			'user_id' => $user_id,
			'url'     => add_query_arg(
				array(
					'action' => 'perftl',
					't'      => TokenService::format( $link_id, $secret ),
				),
				wp_login_url()
			),
		);
	}

	/**
	 * Insert the role-less user. An email WordPress refuses is retried once with a reserved address.
	 *
	 * @param string $name   Display name.
	 * @param string $locale Locale to store; '' follows the site.
	 * @return int User id, or 0.
	 */
	private function insert_user( string $name, string $locale ): int {
		for ( $try = 0; $try < 5; $try++ ) {
			$login = 'perftl-' . strtolower( wp_generate_password( 12, false ) );
			if ( 1 !== preg_match( '/^perftl-[a-z0-9]{12}$/', $login ) || username_exists( $login ) ) {
				continue;
			}
			$data = array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'display_name' => $name,
				'nickname'     => $name,
				'user_email'   => '',
				'role'         => '',
				'locale'       => $locale,
			);
			$id   = wp_insert_user( $data );
			if ( is_wp_error( $id ) ) {
				$data['user_email'] = $login . '@' . self::EMAIL_DOMAIN;
				$id                 = wp_insert_user( $data );
			}
			return is_wp_error( $id ) ? 0 : (int) $id;
		}
		return 0;
	}

	/**
	 * Remove what was made and return the failure.
	 *
	 * @param int $user_id User id.
	 * @param int $link_id Link id, or 0 when no row exists.
	 */
	private function undo( int $user_id, int $link_id ): WP_Error {
		if ( $link_id > 0 ) {
			$this->repo->set_state( $link_id, LinkRepository::STATE_REVOKED, 'creation failed' );
		}
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		wp_delete_user( $user_id );
		return $this->failed();
	}

	/**
	 * The failure error; it holds no token.
	 */
	private function failed(): WP_Error {
		return new WP_Error( 'perftl_create_failed', __( 'The temporary login could not be created. Nothing was left behind.', 'performant-temporary-login' ) );
	}
}
