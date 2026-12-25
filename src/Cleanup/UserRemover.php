<?php
/**
 * Removes a link's temporary user safely.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Cleanup;

use Performant\TemporaryLogin\Links\Link;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Log\UseLog;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * SPEC §6.4, §6.6, §15.4. Does not decide when to remove; only removes, or records why it could not.
 * No permission check here: callers check, or run as the system.
 */
final class UserRemover {

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Link rows.
	 */
	public function __construct( private LinkRepository $links ) {}

	/**
	 * Remove the link's temporary user, giving their posts to the creator or the lowest-ID administrator.
	 *
	 * @param Link $link The link.
	 * @return true|WP_Error True when removed or already gone; perftl_not_ours or perftl_remove_failed.
	 */
	public function remove( Link $link ): bool|WP_Error {
		$id = $link->user_id;
		if ( $id <= 0 || ! get_userdata( $id ) ) {
			return true;
		}
		if ( (int) get_user_meta( $id, LinkRepository::USER_META, true ) !== $link->id ) {
			return new WP_Error( 'perftl_not_ours', __( 'That user does not belong to this link.', 'performant-temporary-login' ) );
		}

		WP_Session_Tokens::get_instance( $id )->destroy_all();
		( new WP_User( $id ) )->set_role( '' );

		$reassign = $this->heir( $link );
		if ( 0 === $reassign ) {
			return $this->failed( $link, 'No administrator to give the posts to.' );
		}

		$this->delete( $id, $reassign );
		clean_user_cache( $id );
		if ( $this->still_here( $id ) ) {
			return $this->failed( $link, 'WordPress did not delete the user.' );
		}

		$this->links->set_state( $link->id, $link->state, '' );
		UseLog::write( UseLog::REMOVE, $link->id, $link->creator_id, UseLog::is_web_request() );
		return true;
	}

	/**
	 * Who gets the posts: the creator, else the administrator with the lowest ID.
	 *
	 * @param Link $link The link.
	 * @return int User id, or 0 when there is nobody.
	 */
	private function heir( Link $link ): int {
		if ( $link->creator_id > 0 && $link->creator_id !== $link->user_id && get_userdata( $link->creator_id ) ) {
			return $link->creator_id;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
				'fields'  => 'ID',
				'exclude' => array( $link->user_id ),
			)
		);
		return $admins ? (int) $admins[0] : 0;
	}

	/**
	 * Delete the user. On multisite core's wpmu_delete_user() would delete the posts, so leave the site first.
	 *
	 * @param int $id       User id.
	 * @param int $reassign Who gets the posts.
	 */
	private function delete( int $id, int $reassign ): void {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		if ( ! is_multisite() ) {
			wp_delete_user( $id, $reassign );
			return;
		}
		if ( ! function_exists( 'wpmu_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		remove_user_from_blog( $id, get_current_blog_id(), $reassign );
		clean_user_cache( $id );
		if ( array() === get_blogs_of_user( $id ) ) {
			wpmu_delete_user( $id );
		}
	}

	/**
	 * Whether the user still exists (single site) or still belongs to this site (multisite).
	 *
	 * @param int $id User id.
	 * @return bool
	 */
	private function still_here( int $id ): bool {
		if ( ! get_userdata( $id ) ) {
			return false;
		}
		return ! is_multisite() || is_user_member_of_blog( $id, get_current_blog_id() );
	}

	/**
	 * Keep the role-less user and write the reason on the link row.
	 *
	 * @param Link   $link Link.
	 * @param string $note Reason, in plain words.
	 * @return WP_Error
	 */
	private function failed( Link $link, string $note ): WP_Error {
		$note = substr( $note, 0, 255 );
		$this->links->set_state( $link->id, $link->state, $note );
		UseLog::write( UseLog::REMOVE_FAILED, $link->id, $link->creator_id, UseLog::is_web_request() );
		return new WP_Error( 'perftl_remove_failed', $note );
	}
}
