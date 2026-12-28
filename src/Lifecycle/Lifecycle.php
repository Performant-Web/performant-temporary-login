<?php
/**
 * Activation, deactivation and uninstall (CORE C12).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Lifecycle;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Links\Revoker;

/**
 * Creates and verifies the tables, runs the hourly event, and removes everything on uninstall.
 */
final class Lifecycle {

	public const DB_VERSION = '1';
	public const OPTION     = 'perftl_db_version';
	public const CRON_HOOK  = 'perftl_cleanup';

	/**
	 * Activation callback. Per site only: a network-wide activation is refused (SPEC §11).
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide ) {
			wp_die(
				esc_html__( 'Performant Temporary Login works per site. Activate it on each site instead of the whole network.', 'performant-temporary-login' ),
				'',
				array(
					'back_link' => true,
					'link_url'  => esc_url( network_admin_url( 'plugins.php' ) ),
					'link_text' => esc_html__( 'Back to the network Plugins screen', 'performant-temporary-login' ),
				)
			);
		}
		self::install();
	}

	/**
	 * Create the tables, record the version only if both exist, and schedule the hourly event.
	 * Safe to run again; never throws.
	 */
	public static function install(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		foreach ( Schema::statements() as $statement ) {
			dbDelta( $statement );
		}
		if ( self::tables_exist() ) {
			update_option( self::OPTION, self::DB_VERSION, false );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Deactivation callback: revoke every live link (removing its user), stop the event, and keep
	 * the tables, the option and every row (SPEC §14). Without the tables there is nothing to revoke.
	 */
	public static function deactivate(): void {
		if ( self::tables_ok() ) {
			self::revoke_live_links();
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Revoke every live link. A user who cannot be removed stays on the list with its note.
	 */
	private static function revoke_live_links(): void {
		$links = new LinkRepository();
		( new Revoker( $links, new UserRemover( $links ) ) )->revoke_all();
	}

	/**
	 * Whether the stored schema version is the current one (one query, non-autoloaded option).
	 */
	public static function tables_ok(): bool {
		return get_option( self::OPTION ) === self::DB_VERSION;
	}

	/**
	 * Add both tables to the list dropped when a site is deleted.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $blog_id The deleted site.
	 * @return string[]
	 */
	public static function drop_tables_on_site_delete( $tables, $blog_id = 0 ): array {
		global $wpdb;
		return array_merge( (array) $tables, array_values( Schema::tables( $wpdb->get_blog_prefix( (int) $blog_id ) ) ) );
	}

	/**
	 * Remove this plugin's data from the current site: tables, option, transients, event.
	 */
	public static function uninstall_site(): void {
		global $wpdb;
		$keep_log = KeepData::is_on();
		self::remove_left_behind_users();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own tables; names are built from the prefix.
		foreach ( Schema::current_tables() as $name => $table ) {
			if ( $keep_log && 'log' === $name ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		delete_option( self::OPTION );
		delete_option( KeepData::OPTION );
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_perftl_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perftl_' ) . '%'
			)
		);
		// phpcs:enable
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Delete every user that still carries our link meta, giving posts to the lowest-ID administrator.
	 * A user with nobody to give posts to is kept: we never delete content (SPEC §7).
	 */
	private static function remove_left_behind_users(): void {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$ids = get_users(
			array(
				'meta_key'     => LinkRepository::USER_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- One-off, at uninstall.
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => -1,
			)
		);
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$heirs = get_users(
				array(
					'role'    => 'administrator',
					'orderby' => 'ID',
					'number'  => 1,
					'fields'  => 'ID',
					'exclude' => array( $id ),
				)
			);
			if ( ! $heirs ) {
				continue;
			}
			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
				remove_user_from_blog( $id, get_current_blog_id(), (int) $heirs[0] );
				if ( array() === get_blogs_of_user( $id ) ) {
					wpmu_delete_user( $id );
				}
			} else {
				wp_delete_user( $id, (int) $heirs[0] );
			}
		}
	}

	/**
	 * Uninstall on a single site, or on every site of a network.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::uninstall_site();
			restore_current_blog();
		}
	}

	/**
	 * Whether both tables exist on the current site.
	 */
	private static function tables_exist(): bool {
		global $wpdb;
		foreach ( Schema::current_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checking our own table.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return false;
			}
		}
		return true;
	}
}
