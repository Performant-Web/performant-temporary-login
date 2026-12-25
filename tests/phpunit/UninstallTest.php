<?php
/**
 * Uninstall leaves nothing behind.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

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
}
