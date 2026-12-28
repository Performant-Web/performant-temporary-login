<?php
/**
 * Uninstall leaves nothing behind.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\KeepData;
use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::uninstall().
 */
class UninstallTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		Lifecycle::uninstall();
		parent::tear_down();
	}

	public function test_nothing_with_our_prefix_remains() {
		global $wpdb;
		Lifecycle::activate( false );
		set_transient( 'perftl_fail_abc', 1, 900 );

		Lifecycle::uninstall();
		wp_cache_flush();

		$like = '%' . $wpdb->esc_like( 'perftl' ) . '%';
		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) ); // phpcs:ignore WordPress.DB
		$this->assertEmpty( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perftl' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
	}

	public function test_left_behind_users_are_removed_and_ordinary_users_stay() {
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		$ours  = array( self::factory()->user->create( array( 'role' => '' ) ), self::factory()->user->create( array( 'role' => '' ) ) );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( $ours as $id ) {
			update_user_meta( $id, 'perftl_link_id', 5 );
		}

		Lifecycle::uninstall();
		wp_cache_flush();

		foreach ( $ours as $id ) {
			$this->assertFalse( get_userdata( $id ) );
			$this->assertSame( '', get_user_meta( $id, 'perftl_link_id', true ) );
		}
		$this->assertNotFalse( get_userdata( $other ) );
	}

	public function test_keep_data_keeps_the_log_only() {
		global $wpdb;
		Lifecycle::activate( false );
		update_option( KeepData::OPTION, '1', false );

		Lifecycle::uninstall();

		$this->assertSame( $wpdb->prefix . 'perftl_log', $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'perftl_log' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'perftl_links' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertFalse( get_option( KeepData::OPTION ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}perftl_log" ); // phpcs:ignore WordPress.DB
	}
}
