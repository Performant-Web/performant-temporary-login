<?php
/**
 * Log retention: 30 days after a link ends, and at most 5,000 rows, oldest first (SPEC §7, §8 F5, §12).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\ExpiryCleaner;
use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Log\UseLog;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Rows are written with explicit logged_at values, so the injected $now decides what is old.
 */
class LogRetentionTest extends LinkTestCase {

	private const NOW = 200 * DAY_IN_SECONDS;

	/**
	 * Insert a log row at a given time, bypassing UseLog::write() which stamps time().
	 *
	 * @param int    $logged_at Unix time of the row.
	 * @param string $event     Event name.
	 * @param int    $link_id   Link id, 0 for an unknown link.
	 * @return int Row id.
	 */
	private function row( int $logged_at, string $event, int $link_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; the test sets logged_at itself.
		$wpdb->insert(
			Schema::current_tables()['log'],
			array(
				'logged_at'  => $logged_at,
				'event'      => $event,
				'link_id'    => $link_id,
				'creator_id' => 1,
				'address'    => '',
			),
			array( '%d', '%s', '%d', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Log row ids that exist for a link.
	 *
	 * @param int $link_id Link id.
	 * @return int[]
	 */
	private function rows_for( int $link_id ): array {
		global $wpdb;
		$table = Schema::current_tables()['log'];
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE link_id = %d", $link_id ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Number of log rows in the table.
	 */
	private function count_rows(): int {
		global $wpdb;
		$table = Schema::current_tables()['log'];
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A link in the given state, expiring at the given time.
	 *
	 * @param string $state      Link state.
	 * @param int    $expires_at Expiry, unix time.
	 * @return int Link id.
	 */
	private function link( string $state, int $expires_at ): int {
		$id = $this->make( array( 'expires_at' => $expires_at ) );
		$this->repo->set_state( $id, $state );
		return $id;
	}

	public function test_a_link_revoked_31_days_ago_loses_all_its_rows_including_the_create_row() {
		$link   = $this->link( 'revoked', self::NOW + DAY_IN_SECONDS );
		$create = $this->row( self::NOW - 40 * DAY_IN_SECONDS, UseLog::CREATE, $link );
		$this->row( self::NOW - 31 * DAY_IN_SECONDS, UseLog::REVOKE, $link );
		$this->row( self::NOW - 31 * DAY_IN_SECONDS, UseLog::REMOVE, $link );

		UseLog::prune( self::NOW );

		$this->assertSame( array(), $this->rows_for( $link ) );
		$this->assertNotContains( $create, $this->rows_for( $link ) );
	}

	public function test_a_link_revoked_29_days_ago_keeps_its_create_row() {
		$link   = $this->link( 'revoked', self::NOW + DAY_IN_SECONDS );
		$create = $this->row( self::NOW - 40 * DAY_IN_SECONDS, UseLog::CREATE, $link );
		$this->row( self::NOW - 29 * DAY_IN_SECONDS, UseLog::REVOKE, $link );

		UseLog::prune( self::NOW );

		$this->assertContains( $create, $this->rows_for( $link ) );
		$this->assertCount( 2, $this->rows_for( $link ) );
	}

	public function test_a_link_still_live_keeps_old_rows() {
		$link = $this->link( 'active', self::NOW + 10 * DAY_IN_SECONDS );
		$this->row( self::NOW - 40 * DAY_IN_SECONDS, UseLog::CREATE, $link );

		UseLog::prune( self::NOW );

		$this->assertCount( 1, $this->rows_for( $link ) );
	}

	public function test_an_unused_link_past_its_expiry_counts_as_ended() {
		$link = $this->link( 'active', self::NOW - 31 * DAY_IN_SECONDS );
		$this->row( self::NOW - 40 * DAY_IN_SECONDS, UseLog::CREATE, $link );

		UseLog::prune( self::NOW );

		$this->assertSame( array(), $this->rows_for( $link ) );
	}

	public function test_a_refusal_for_an_unknown_link_goes_after_30_days_and_stays_before() {
		$old   = $this->row( self::NOW - 31 * DAY_IN_SECONDS, UseLog::REFUSE, 0 );
		$young = $this->row( self::NOW - 29 * DAY_IN_SECONDS, UseLog::REFUSE, 0 );

		UseLog::prune( self::NOW );

		$this->assertSame( 1, $this->count_rows() );
		$this->assertSame( array( $young ), $this->rows_for( 0 ) );
		$this->assertNotContains( $old, $this->rows_for( 0 ) );
	}

	public function test_over_the_cap_the_oldest_rows_go_first() {
		$ids = array();
		for ( $i = 0; $i < UseLog::MAX_ROWS + 10; $i++ ) {
			// Later ids are logged earlier, so the oldest by time is not the oldest by id.
			$ids[] = $this->row( self::NOW - DAY_IN_SECONDS - $i, UseLog::REFUSE, 0 );
		}

		UseLog::prune( self::NOW );

		$this->assertSame( UseLog::MAX_ROWS, $this->count_rows() );
		$deleted = array_slice( $ids, UseLog::MAX_ROWS );
		foreach ( $deleted as $id ) {
			$this->assertNotContains( $id, $this->rows_for( 0 ) );
		}
	}

	public function test_the_expiry_run_prunes_the_log() {
		$link = $this->link( 'revoked', self::NOW + DAY_IN_SECONDS );
		$this->row( self::NOW - 40 * DAY_IN_SECONDS, UseLog::CREATE, $link );
		$this->assertCount( 1, $this->rows_for( $link ) );

		( new ExpiryCleaner( $this->repo, new UserRemover( $this->repo ) ) )->run( self::NOW );

		$this->assertSame( array(), $this->rows_for( $link ) );
	}
}
