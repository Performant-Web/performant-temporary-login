<?php
/**
 * The browser's signed-in user when it is not the user a link signs in (SPEC §13, #16).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Login;

use WP_User;

/**
 * Core's sign-in only replaces the cookie, so the earlier session would stay valid on the server.
 * Ending it here means nobody can pick it up again from this browser.
 */
final class OtherSession {

	/**
	 * The user signed in on this browser, when that is someone other than the link's user.
	 *
	 * @param int $link_user_id The temporary user the link signs in.
	 * @return WP_User|null Null when nobody, or the link's own user, is signed in.
	 */
	public static function signed_in_as_other( int $link_user_id ): ?WP_User {
		$current = wp_get_current_user();
		if ( 0 === $current->ID || $current->ID === $link_user_id ) {
			return null;
		}
		return $current;
	}

	/**
	 * Destroy the current session and clear its cookie. Called only after the link is spent,
	 * so a refused request never signs anyone out.
	 */
	public static function end(): void {
		wp_destroy_current_session();
		wp_clear_auth_cookie();
	}
}
