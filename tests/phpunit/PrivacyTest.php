<?php
/**
 * Privacy: exporter, eraser and policy text for the log (SPEC §7, §13, CORE C13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Log\UseLog;
use Performant\TemporaryLogin\Privacy\Privacy;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Calls the registered callbacks the way core's privacy tools do.
 */
class PrivacyTest extends LinkTestCase {

	/**
	 * Insert log rows for a creator.
	 *
	 * @param int $creator_id Creator.
	 * @param int $count      Rows.
	 * @param int $link_id    Link id.
	 */
	private function rows( int $creator_id, int $count, int $link_id = 7 ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			// phpcs:ignore WordPress.DB -- Our own table.
			$wpdb->insert(
				Schema::current_tables()['log'],
				array(
					'logged_at'  => 1700000000 + $i,
					'event'      => UseLog::CREATE,
					'link_id'    => $link_id,
					'creator_id' => $creator_id,
					'address'    => '203.0.113.' . ( $creator_id % 250 ),
				),
				array( '%d', '%s', '%d', '%d', '%s' )
			);
		}
	}

	/**
	 * The address column for a creator's rows.
	 *
	 * @param int $creator_id Creator.
	 * @return string[]
	 */
	private function addresses( int $creator_id ): array {
		global $wpdb;
		$table = Schema::current_tables()['log'];
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT address FROM {$table} WHERE creator_id = %d ORDER BY id", $creator_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_column( $rows, 'address' );
	}

	private function registered( string $filter ): callable {
		$registered = apply_filters( $filter, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's privacy filters.
		$this->assertArrayHasKey( 'performant-temporary-login', $registered );
		return $registered['performant-temporary-login']['exporter_callback'] ?? $registered['performant-temporary-login']['callback'];
	}

	public function test_exporter_returns_only_that_users_rows_with_four_fields() {
		$first  = $this->admin();
		$second = $this->admin();
		$this->rows( $first->ID, 3 );
		$this->rows( $second->ID, 2 );

		$result = call_user_func( $this->registered( 'wp_privacy_personal_data_exporters' ), $first->user_email, 1 );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 3, $result['data'] );
		$item = $result['data'][0];
		$this->assertSame( 'perftl-log', $item['group_id'] );
		$this->assertSame( 'Temporary Login log', $item['group_label'] );
		$this->assertSame( array( 'Time', 'Event', 'Link', 'Address' ), array_column( $item['data'], 'name' ) );
		$this->assertSame( array( '2023-11-14T22:13:20+00:00', 'Link created', '#7', '203.0.113.' . ( $first->ID % 250 ) ), array_column( $item['data'], 'value' ) );
	}

	public function test_eraser_blanks_that_users_addresses_and_keeps_the_rows() {
		$first  = $this->admin();
		$second = $this->admin();
		$this->rows( $first->ID, 3 );
		$this->rows( $second->ID, 2 );
		$others = $this->addresses( $second->ID );

		$result = call_user_func( $this->registered( 'wp_privacy_personal_data_erasers' ), $first->user_email, 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertSame( array( 'Temporary Login keeps its event rows, without the address, until 30 days after each link ends.' ), $result['messages'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( array( '', '', '' ), $this->addresses( $first->ID ) );
		$this->assertSame( $others, $this->addresses( $second->ID ) );
	}

	public function test_unknown_email_returns_no_data() {
		$this->rows( $this->admin()->ID, 2 );

		$export = call_user_func( $this->registered( 'wp_privacy_personal_data_exporters' ), 'nobody@example.org', 1 );
		$erase  = call_user_func( $this->registered( 'wp_privacy_personal_data_erasers' ), 'nobody@example.org', 1 );

		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );
		$this->assertFalse( $erase['items_removed'] );
		$this->assertFalse( $erase['items_retained'] );
		$this->assertTrue( $erase['done'] );
	}

	public function test_600_rows_export_in_two_pages() {
		$admin = $this->admin();
		$this->rows( $admin->ID, 600 );
		$export = $this->registered( 'wp_privacy_personal_data_exporters' );

		$first  = call_user_func( $export, $admin->user_email, 1 );
		$second = call_user_func( $export, $admin->user_email, 2 );

		$this->assertCount( 500, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 100, $second['data'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_policy_text_is_registered_and_names_30_days() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_content' ) ) );
		// Core accepts policy text only during admin_init; running every admin_init callback would call out to WordPress.org.
		global $wp_current_filter;
		set_current_screen( 'dashboard' );
		$wp_current_filter[] = 'admin_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		Privacy::add_policy_content();
		array_pop( $wp_current_filter );
		set_current_screen( 'front' );

		$texts = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name' );
		$this->assertArrayHasKey( 'Performant Temporary Login', $texts );
		$this->assertStringContainsString( '30 days', $texts['Performant Temporary Login'] );
	}
}
