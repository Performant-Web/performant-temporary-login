<?php
/**
 * The "keep data" choice and its tick box (SPEC §14).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Lifecycle;

use Performant\TemporaryLogin\Admin\AdminScreen;

/**
 * One non-autoloaded option, set from a tick box under the Links list. Ticked, uninstall keeps the log table only.
 */
final class KeepData {

	public const OPTION = 'perftl_keep_data';
	public const ACTION = 'perftl_keep_data';

	/**
	 * Hook the handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Whether uninstall should keep the log.
	 */
	public static function is_on(): bool {
		return '1' === get_option( self::OPTION, '' );
	}

	/**
	 * Save the tick box.
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'performant-temporary-login' ), '', array( 'response' => 403 ) );
		}
		if ( isset( $_POST['keep_data'] ) ) {
			update_option( self::OPTION, '1', false );
		} else {
			delete_option( self::OPTION );
		}
		wp_safe_redirect( add_query_arg( 'perftl_notice', 'keep_saved', AdminScreen::url() ), 303 );
		exit;
	}

	/**
	 * Print the tick box form.
	 */
	public static function render(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( self::is_on(), true, false ) . '> ';
		echo esc_html__( 'Keep the log when the plugin is deleted. Links and any temporary user still present are always removed.', 'performant-temporary-login' ) . '</label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'performant-temporary-login' ) . '</button></p></form>';
	}
}
