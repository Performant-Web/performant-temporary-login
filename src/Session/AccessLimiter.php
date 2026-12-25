<?php
/**
 * Takes user, link and password powers away from temporary users, whatever their role.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Session;

use Performant\TemporaryLogin\Links\LinkRepository;
use WP_Error;
use WP_User;

/**
 * SPEC §6.5, §9 component 9. The role's other powers stay as the creator chose (§13).
 * Each callback reads only the user meta cache core has already primed, so it costs no query.
 */
final class AccessLimiter {

	/**
	 * Capabilities refused to a temporary user. Making links needs create_users and promote_users,
	 * so refusing those also stops a temporary user making links. edit_user covers their own
	 * profile too, because a profile edit can change the password and email.
	 *
	 * @var array<string,true>
	 */
	private const REFUSED_CAPS = array(
		'create_users'         => true,
		'add_users'            => true,
		'edit_users'           => true,
		'edit_user'            => true,
		'promote_users'        => true,
		'promote_user'         => true,
		'delete_users'         => true,
		'delete_user'          => true,
		'remove_users'         => true,
		'remove_user'          => true,
		'manage_network_users' => true,
		'create_app_password'  => true,
		'list_app_passwords'   => true,
		'read_app_password'    => true,
		'edit_app_password'    => true,
		'delete_app_passwords' => true,
		'delete_app_password'  => true,
	);

	/** Add the filters. */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'filter_meta_cap' ), 10, 4 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( self::class, 'filter_app_passwords' ), 10, 2 );
		add_filter( 'authenticate', array( self::class, 'filter_authenticate' ), 99 );
		add_filter( 'allow_password_reset', array( self::class, 'filter_password_reset' ), 10, 2 );
	}

	/**
	 * Whether the user was made by a link. The one place that says so.
	 *
	 * @param int $user_id User id.
	 */
	public static function is_temporary( int $user_id ): bool {
		return $user_id > 0 && '' !== (string) get_user_meta( $user_id, LinkRepository::USER_META, true );
	}

	/**
	 * Refuse the listed capabilities to a temporary user.
	 *
	 * @param string[] $caps    Primitive caps the check needs.
	 * @param string   $cap     Capability asked for.
	 * @param int      $user_id User id.
	 * @param mixed[]  $args    Extra arguments.
	 * @return string[]
	 */
	public static function filter_meta_cap( $caps, $cap, $user_id, $args = array() ) {
		unset( $args );
		if ( isset( self::REFUSED_CAPS[ $cap ] ) && self::is_temporary( (int) $user_id ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * No application passwords for a temporary user.
	 *
	 * @param bool    $available Whether they are available.
	 * @param WP_User $user      User.
	 */
	public static function filter_app_passwords( $available, $user = null ): bool {
		return $user instanceof WP_User && self::is_temporary( $user->ID ) ? false : (bool) $available;
	}

	/**
	 * Refuse password sign-in for a temporary user. The link sign-in does not go through authenticate.
	 *
	 * @param WP_User|WP_Error|null $user Result of the earlier handlers.
	 * @return WP_User|WP_Error|null
	 */
	public static function filter_authenticate( $user ) {
		if ( $user instanceof WP_User && self::is_temporary( $user->ID ) ) {
			return new WP_Error(
				'perftl_password_blocked',
				__( 'This account can only sign in with its temporary link.', 'performant-temporary-login' )
			);
		}
		return $user;
	}

	/**
	 * No password reset for a temporary user.
	 *
	 * @param bool $allow   Whether reset is allowed.
	 * @param int  $user_id User id.
	 */
	public static function filter_password_reset( $allow, $user_id = 0 ): bool {
		return self::is_temporary( (int) $user_id ) ? false : (bool) $allow;
	}
}
