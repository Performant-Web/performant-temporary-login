<?php
/**
 * The sign-in link endpoint: a confirm page on GET, one spent use and a sign-in on POST (SPEC §8 F2, §9, §13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Login;

use Performant\TemporaryLogin\Links\Link;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Log\UseLog;
use Performant\TemporaryLogin\Roles\RoleGuard;
use Performant\TemporaryLogin\Token\TokenService;

/**
 * Runs on `login_form_perftl`, so only on wp-login.php. The token is read from the request and never
 * written to a log, an option, a redirect URL, a header or a message.
 */
final class LoginEndpoint {

	private const GENERIC = 'This link is not valid.';

	/**
	 * Link storage.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $repo;

	/**
	 * Refusal counter.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Id of the link the request named, even when it was refused; 0 when none. For the log.
	 *
	 * @var int
	 */
	private int $seen_link = 0;

	/**
	 * Creator of that link; 0 when none.
	 *
	 * @var int
	 */
	private int $seen_creator = 0;

	/**
	 * Sends one header line; injected so tests can read the headers.
	 *
	 * @var callable
	 */
	private $send_header;

	/**
	 * Ends the request; injected so tests can continue after a response.
	 *
	 * @var callable
	 */
	private $terminate;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository|null $repo        Repository; a default one when null.
	 * @param RateLimiter|null    $limiter     Limiter; a default one when null.
	 * @param callable|null       $send_header Receives a header line; defaults to header().
	 * @param callable|null       $terminate   Ends the request; defaults to exit.
	 */
	public function __construct( ?LinkRepository $repo = null, ?RateLimiter $limiter = null, ?callable $send_header = null, ?callable $terminate = null ) {
		$this->repo        = $repo ?? new LinkRepository();
		$this->limiter     = $limiter ?? new RateLimiter();
		$this->send_header = $send_header ?? static function ( string $line ): void {
			header( $line );
		};
		$this->terminate   = $terminate ?? static function (): void {
			exit;
		};
	}

	/**
	 * Hook the endpoint on wp-login.php.
	 */
	public static function register(): void {
		add_action(
			'login_form_perftl',
			static function (): void {
				( new self() )->handle();
			}
		);
	}

	/**
	 * Answer one request to `wp-login.php?action=perftl`.
	 */
	public function handle(): void {
		$this->send_headers();

		$address = RateLimiter::address();
		if ( $this->limiter->is_blocked( $address ) ) {
			( $this->send_header )( 'Retry-After: ' . $this->limiter->retry_after( $address ) );
			$this->page( 429, __( 'Too many attempts. Try again in a few minutes.', 'performant-temporary-login' ) );
			return;
		}

		$is_post = $this->is_post();
		$link    = $this->authenticate( $this->token( $is_post ) );
		if ( is_string( $link ) ) {
			$this->refuse( $link );
			return;
		}

		if ( ! $is_post ) {
			$this->confirm_page( $link, $this->token( false ) );
			return;
		}
		$this->redeem( $link );
	}

	/**
	 * Steps 3 to 6 of the order in SPEC §8 F2.
	 *
	 * @param string $token The token from the request, '' when missing.
	 * @return Link|string The live link, or the refusal message.
	 */
	private function authenticate( string $token ): Link|string {
		$parsed = TokenService::parse( $token );
		$link   = null === $parsed ? null : $this->repo->find( $parsed['id'] );

		$this->seen_link    = null === $link ? 0 : $link->id;
		$this->seen_creator = null === $link ? 0 : $link->creator_id;

		// An unknown id or malformed token still does the same hashing work as a wrong secret.
		$proven = TokenService::matches( null === $parsed ? '' : $parsed['secret'], null === $link ? TokenService::DUMMY_HASH : $link->token_hash );
		if ( null === $link || ! $proven ) {
			return __( self::GENERIC, 'performant-temporary-login' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}

		return $this->state_message( $link ) ?? $link;
	}

	/**
	 * Why a proven link cannot be used now, or null when it can.
	 *
	 * @param Link $link The proven link.
	 * @return string|null
	 */
	private function state_message( Link $link ): ?string {
		if ( LinkRepository::STATE_REVOKED === $link->state ) {
			return __( 'This link was revoked.', 'performant-temporary-login' );
		}
		if ( $link->expires_at <= time() || LinkRepository::STATE_EXPIRED === $link->state ) {
			return __( 'This link has expired.', 'performant-temporary-login' );
		}
		if ( LinkRepository::STATE_USED === $link->state ) {
			return __( 'This link was already used.', 'performant-temporary-login' );
		}

		$creator = get_userdata( $link->creator_id );
		if ( false === $creator || false === get_userdata( $link->user_id ) || ! RoleGuard::is_allowed( $creator, $link->role ) ) {
			return __( 'This link can no longer be used.', 'performant-temporary-login' );
		}
		return null;
	}

	/**
	 * Check the nonce, spend one use, sign in and redirect.
	 *
	 * @param Link $link The live link.
	 */
	private function redeem( Link $link ): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( false === wp_verify_nonce( $nonce, 'perftl_redeem_' . $link->id ) ) {
			$this->refuse( __( 'This page has expired. Open the link again.', 'performant-temporary-login' ) );
			return;
		}

		if ( ! $this->repo->spend( $link->id, time() ) ) {
			// The other of two simultaneous requests won; say why from the row as it is now.
			$fresh = $this->repo->find( $link->id );
			$this->refuse( null === $fresh ? __( self::GENERIC, 'performant-temporary-login' ) : ( $this->state_message( $fresh ) ?? __( 'This link was already used.', 'performant-temporary-login' ) ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			return;
		}

		// Only now: a refused or lost POST must not sign out the browser's current user.
		if ( null !== OtherSession::signed_in_as_other( $link->user_id ) ) {
			OtherSession::end();
		}

		// Not remembered: the browser cookie ends with the session, and the server-side expiry is capped to the link elsewhere.
		wp_set_auth_cookie( $link->user_id, false );
		wp_set_current_user( $link->user_id );

		UseLog::write( UseLog::USE, $link->id, $link->creator_id, true );

		/**
		 * Fires after a link was used to sign in. Carries the link id, never the token.
		 *
		 * @param int $link_id The link row id.
		 */
		do_action( 'perftl_link_used', $link->id );

		wp_safe_redirect( $this->target( $link ), 303 );
		( $this->terminate )();
	}

	/**
	 * Where to land: the link's path on this site when still valid, otherwise the dashboard.
	 *
	 * @param Link $link The link.
	 * @return string
	 */
	private function target( Link $link ): string {
		$default = admin_url();
		if ( '' === $link->redirect_path ) {
			return $default;
		}
		return wp_validate_redirect( home_url( $link->redirect_path ), $default );
	}

	/**
	 * The confirm page. Nothing is spent here, so a link preview cannot use up a one-time link.
	 *
	 * @param Link   $link  The live link.
	 * @param string $token The token, for the hidden field.
	 */
	private function confirm_page( Link $link, string $token ): void {
		$user = get_userdata( $link->user_id );
		$role = wp_roles()->role_names[ $link->role ] ?? $link->role;
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $link->expires_at );

		status_header( 200 );
		\login_header( __( 'Temporary sign-in', 'performant-temporary-login' ) );
		?>
		<form method="post" action="<?php echo esc_url( site_url( 'wp-login.php?action=perftl', 'login_post' ) ); ?>">
			<p><strong>
			<?php
			/* translators: %s: the name of the temporary user. */
			echo esc_html( sprintf( __( 'Sign in as %s', 'performant-temporary-login' ), $user ? $user->display_name : '' ) );
			?>
			</strong></p>
			<p>
			<?php
			/* translators: %s: a role name. */
			echo esc_html( sprintf( __( 'Role: %s', 'performant-temporary-login' ), translate_user_role( $role ) ) );
			?>
			</p>
			<p>
			<?php
			/* translators: %s: a date and time. */
			echo esc_html( sprintf( __( 'This link expires %s.', 'performant-temporary-login' ), $date ) );
			?>
			</p>
			<?php $this->other_session_notice( $link ); ?>
			<p><?php esc_html_e( 'Signing in with this link skips any second sign-in step, such as two-factor.', 'performant-temporary-login' ); ?></p>
			<input type="hidden" name="t" value="<?php echo esc_attr( $token ); ?>" />
			<?php wp_nonce_field( 'perftl_redeem_' . $link->id ); ?>
			<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Sign in', 'performant-temporary-login' ); ?>" /></p>
		</form>
		<?php
		\login_footer();
		( $this->terminate )();
	}

	/**
	 * Say whose session the sign-in will end, when the browser has one.
	 *
	 * @param Link $link The live link.
	 */
	private function other_session_notice( Link $link ): void {
		$other = OtherSession::signed_in_as_other( $link->user_id );
		if ( null === $other ) {
			return;
		}
		/* translators: %s: the display name of the user currently signed in on this browser. */
		echo '<p>' . esc_html( sprintf( __( 'You are signed in as %s. Continuing signs you out of that account first.', 'performant-temporary-login' ), $other->display_name ) ) . '</p>';
	}

	/**
	 * Show a refusal (403) and count it against the address.
	 *
	 * @param string $message What to tell the visitor.
	 */
	private function refuse( string $message ): void {
		UseLog::write( UseLog::REFUSE, $this->seen_link, $this->seen_creator, true );
		$this->limiter->record_refusal( RateLimiter::address() );
		$this->page( 403, $message );
	}

	/**
	 * A message page with core's login chrome.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message The text.
	 */
	private function page( int $status, string $message ): void {
		status_header( $status );
		\login_header( __( 'Temporary sign-in', 'performant-temporary-login' ), '<p class="message">' . esc_html( $message ) . '</p>' );
		\login_footer();
		( $this->terminate )();
	}

	/**
	 * Headers for every response of this action.
	 */
	private function send_headers(): void {
		nocache_headers();
		foreach ( array( 'Cache-Control: no-store, private', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex' ) as $line ) {
			( $this->send_header )( $line );
		}
	}

	/**
	 * Whether this request is the POST step.
	 */
	private function is_post(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * Read `t` from the POST body or the query string.
	 *
	 * @param bool $is_post Which step.
	 * @return string '' when missing or not a string.
	 */
	private function token( bool $is_post ): string {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- the token is the credential and is checked by TokenService; the nonce is checked on POST.
		$value = $is_post ? ( $_POST['t'] ?? '' ) : ( $_GET['t'] ?? '' );
		// phpcs:enable
		return is_string( $value ) ? wp_unslash( $value ) : '';
	}
}
