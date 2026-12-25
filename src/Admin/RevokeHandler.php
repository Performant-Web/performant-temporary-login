<?php
/**
 * The admin-post handlers that revoke one link or all of them.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Links\Revoker;

/**
 * Handles admin_post_perftl_revoke and admin_post_perftl_revoke_all (SPEC §8 F4). The redirect carries a
 * notice code and a count, never a name or token.
 */
final class RevokeHandler {

	public const ACTION     = 'perftl_revoke';
	public const ACTION_ALL = 'perftl_revoke_all';

	/**
	 * Hook the handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( new self(), 'handle_one' ) );
		add_action( 'admin_post_' . self::ACTION_ALL, array( new self(), 'handle_all' ) );
	}

	/**
	 * Revoke one link.
	 */
	public function handle_one(): void {
		$link_id = isset( $_POST['link_id'] ) ? absint( wp_unslash( $_POST['link_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked next.
		check_admin_referer( self::ACTION . '_' . $link_id );
		$this->authorize();
		$result = $this->revoker()->revoke( $link_id );
		$this->redirect( true === $result ? array( 'perftl_notice' => 'revoked' ) : array( 'perftl_notice' => 'not_live' ) );
	}

	/**
	 * Revoke every live link.
	 */
	public function handle_all(): void {
		check_admin_referer( self::ACTION_ALL );
		$this->authorize();
		$count = $this->revoker()->revoke_all();
		$this->redirect(
			array(
				'perftl_notice' => 'revoked_all',
				'count'         => (string) $count,
			)
		);
	}

	/**
	 * Same capability check as creating a link.
	 */
	private function authorize(): void {
		if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to revoke temporary logins.', 'performant-temporary-login' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Build the revoker.
	 */
	private function revoker(): Revoker {
		$links = new LinkRepository();
		return new Revoker( $links, new UserRemover( $links ) );
	}

	/**
	 * Redirect (303) to the screen.
	 *
	 * @param array<string,string> $args Query args.
	 */
	private function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( $args, AdminScreen::url() ), 303 );
		exit;
	}
}
