<?php
/**
 * Signs a temporary user out on every request once the link is no longer live.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Session;

use Performant\TemporaryLogin\Links\Link;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * SPEC §6.2, §9 component 8. Does not rely on cron: the check runs on the request itself, before
 * anything else can ask for the current user.
 */
final class SessionEnforcer {

	/**
	 * Link per user id for this request: null means "not live". Read at most once per user.
	 *
	 * @var array<int,Link|null>
	 */
	private array $live = array();

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Link rows.
	 */
	public function __construct( private LinkRepository $links ) {}

	/** Add the filters. */
	public function register(): void {
		add_filter( 'determine_current_user', array( $this, 'filter_current_user' ), 100 );
		add_filter( 'auth_cookie_expiration', array( $this, 'filter_cookie_expiration' ), 100, 3 );
	}

	/**
	 * Return 0 for a temporary user whose link is not live, destroying their sessions.
	 *
	 * @param int|false $user_id User id from the earlier handlers.
	 * @return int|false
	 */
	public function filter_current_user( $user_id ) {
		$id = (int) $user_id;
		if ( $id <= 0 ) {
			return $user_id;
		}
		if ( ! array_key_exists( $id, $this->live ) ) {
			$link_id = (int) get_user_meta( $id, LinkRepository::USER_META, true );
			if ( 0 === $link_id ) {
				return $user_id;
			}
			$this->live[ $id ] = $this->live_link( $link_id );
			if ( null === $this->live[ $id ] ) {
				$this->sign_out( $id );
			}
		}
		return null === $this->live[ $id ] ? 0 : $user_id;
	}

	/**
	 * Cap the auth cookie (and its session token) at the link's expiry.
	 *
	 * @param int|float $length   Lifetime in seconds.
	 * @param int       $user_id  User id.
	 * @param bool      $remember Remember me.
	 * @return int|float
	 */
	public function filter_cookie_expiration( $length, $user_id = 0, $remember = false ) {
		unset( $remember );
		$link_id = (int) get_user_meta( (int) $user_id, LinkRepository::USER_META, true );
		if ( 0 === $link_id ) {
			return $length;
		}
		$link = $this->live_link( $link_id );
		return null === $link ? $length : min( $length, max( 1, $link->expires_at - time() ) );
	}

	/**
	 * The link when it is live: it exists, is active or used, and has not expired.
	 *
	 * @param int $link_id Link id.
	 * @return Link|null
	 */
	private function live_link( int $link_id ): ?Link {
		$link = $this->links->find( $link_id );
		if ( null === $link || $link->expires_at <= time() ) {
			return null;
		}
		$states = array( LinkRepository::STATE_ACTIVE, LinkRepository::STATE_USED );
		return in_array( $link->state, $states, true ) ? $link : null;
	}

	/**
	 * Destroy every session and clear the cookie.
	 *
	 * @param int $user_id User id.
	 */
	private function sign_out( int $user_id ): void {
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		if ( ! headers_sent() ) {
			wp_clear_auth_cookie();
		}
	}
}
