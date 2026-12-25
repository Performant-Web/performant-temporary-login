<?php
/**
 * UseLog: one row per event, never the token (SPEC §6.8, §9 Data).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\ExpiryCleaner;
use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Links\Revoker;
use Performant\TemporaryLogin\Log\UseLog;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Sign-in, refusal and 429 rows are asserted in LoginEndpointTest, which can drive the endpoint.
 */
class UseLogTest extends LinkTestCase {

	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	public function tear_down() {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * All rows, oldest first.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function rows(): array {
		global $wpdb;
		$table = Schema::current_tables()['log'];
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private function create_link( \WP_User $creator ): array {
		$result = ( new LinkFactory( $this->repo ) )->create( $creator, new CreateRequest( 'Helper', 'editor' ) );
		$this->assertIsArray( $result );
		return $result;
	}

	public function test_create_adds_one_row_with_the_address() {
		$admin  = $this->admin();
		$result = $this->create_link( $admin );
		$rows   = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'create', $rows[0]['event'] );
		$this->assertSame( (string) $result['link_id'], $rows[0]['link_id'] );
		$this->assertSame( (string) $admin->ID, $rows[0]['creator_id'] );
		$this->assertSame( '203.0.113.9', $rows[0]['address'] );
	}

	public function test_an_invalid_address_is_stored_empty() {
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		UseLog::write( UseLog::REFUSE, 0, 0, true );
		$this->assertSame( '', $this->rows()[0]['address'] );
	}

	public function test_revoke_adds_one_revoke_row() {
		$admin  = $this->admin();
		$result = $this->create_link( $admin );
		( new Revoker( $this->repo, new UserRemover( $this->repo ) ) )->revoke( $result['link_id'] );
		$events = array_column( $this->rows(), 'event' );
		$this->assertSame( array( 'create', 'revoke', 'remove' ), $events );
		$this->assertSame( '203.0.113.9', $this->rows()[1]['address'] );
	}

	public function test_expiry_run_logs_expire_and_remove_without_an_address() {
		$admin  = $this->admin();
		$result = $this->create_link( $admin );
		add_filter( 'wp_doing_cron', '__return_true' );
		( new ExpiryCleaner( $this->repo, new UserRemover( $this->repo ) ) )->run( time() + 3 * DAY_IN_SECONDS );
		$rows = array_slice( $this->rows(), 1 );
		$this->assertSame( array( 'expire', 'remove' ), array_column( $rows, 'event' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( (string) $result['link_id'], $row['link_id'] );
			$this->assertSame( '', $row['address'] );
		}
	}

	public function test_failed_removal_adds_one_remove_failed_row() {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->marked_link( $user, 999999 );
		foreach ( get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		) as $admin ) {
			( new \WP_User( $admin ) )->set_role( 'subscriber' );
		}
		( new UserRemover( $this->repo ) )->remove( $this->repo->find( $link ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'remove_failed', $rows[0]['event'] );
		$this->assertSame( (string) $link, $rows[0]['link_id'] );
		$this->assertSame( '999999', $rows[0]['creator_id'] );
	}

	public function test_create_still_works_with_the_log_table_dropped() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Schema::current_tables()['log'] ); // phpcs:ignore WordPress.DB
		$result = ( new LinkFactory( $this->repo ) )->create( $this->admin(), new CreateRequest( 'Helper', 'editor' ) );
		$this->assertIsArray( $result );
	}
}
