<?php
/**
 * LinkRepository: rows, paging, spend rules, missing table.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\LinkRepository;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Rows, paging, spend rules, missing table.
 */
class LinkRepositoryTest extends LinkTestCase {

	public function test_insert_round_trips_every_column() {
		$id   = $this->make();
		$link = $this->repo->find( $id );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( 5, 1, 'editor', 1000, 5000, 0, 1, 0, '/wp-admin/', 'active', '' ), array( $link->user_id, $link->creator_id, $link->role, $link->created_at, $link->expires_at, $link->last_used_at, $link->uses_allowed, $link->uses_made, $link->redirect_path, $link->state, $link->removal_note ) );
		$this->assertSame( str_repeat( 'a', 64 ), $link->token_hash );
		$this->assertSame( $id, $this->repo->find_by_user( 5 )->id );
		$this->assertNull( $this->repo->find( $id + 100 ) );
	}

	public function test_set_token_hash_and_set_state() {
		$id = $this->make( array( 'token_hash' => '' ) );
		$this->assertTrue( $this->repo->set_token_hash( $id, str_repeat( 'b', 64 ) ) );
		$this->assertTrue( $this->repo->set_state( $id, LinkRepository::STATE_REVOKED, 'gone' ) );
		$link = $this->repo->find( $id );
		$this->assertSame( str_repeat( 'b', 64 ), $link->token_hash );
		$this->assertSame( array( 'revoked', 'gone' ), array( $link->state, $link->removal_note ) );
	}

	public function test_paging_and_count() {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->make( array( 'user_id' => $i ) );
		}
		$one = array_map( fn( $l ) => $l->id, $this->repo->page( 20, 1 ) );
		$two = $this->repo->page( 20, 2 );
		$this->assertCount( 20, $one );
		$sorted = $one;
		rsort( $sorted );
		$this->assertSame( $sorted, $one );
		$this->assertCount( 5, $two );
		$this->assertSame( 25, $this->repo->count() );
	}

	public function test_unlimited_link_spends_repeatedly() {
		$id = $this->make( array( 'uses_allowed' => 0 ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $this->repo->spend( $id, 2000 ) );
		}
		$link = $this->repo->find( $id );
		$this->assertSame( array( 3, 'active', 2000 ), array( $link->uses_made, $link->state, $link->last_used_at ) );
	}

	public function test_spend_fails_on_dead_rows() {
		foreach ( array( 'revoked', 'expired', 'used' ) as $state ) {
			$id = $this->make();
			$this->repo->set_state( $id, $state );
			$this->assertFalse( $this->repo->spend( $id, 2000 ), $state );
		}
		$this->assertFalse( $this->repo->spend( $this->make( array( 'expires_at' => 2000 ) ), 2000 ) );
	}

	public function test_live_user_ids() {
		$a = $this->make( array( 'user_id' => 7 ) );
		$this->make(
			array(
				'user_id'    => 8,
				'expires_at' => 1500,
			)
		);
		$c = $this->make( array( 'user_id' => 9 ) );
		$this->repo->set_state( $c, LinkRepository::STATE_REVOKED );
		$this->assertSame( array( 7 ), $this->repo->user_ids_of_live_links( 2000 ) );
		$this->assertGreaterThan( 0, $a );
	}

	public function test_live_ids_are_active_or_used_unexpired_in_id_order() {
		$first = $this->make( array( 'user_id' => 1 ) );
		$used  = $this->make( array( 'user_id' => 2 ) );
		$this->make(
			array(
				'user_id'    => 3,
				'expires_at' => 1500,
			)
		);
		$this->make( array( 'user_id' => 4 ) );
		$this->repo->set_state( $used, LinkRepository::STATE_USED );
		$this->repo->set_state( $this->make( array( 'user_id' => 5 ) ), LinkRepository::STATE_REVOKED );

		$this->assertSame( array( $first, $used, $first + 3 ), $this->repo->live_ids( 2000 ) );
	}

	public function test_missing_table_gives_empty_values_and_no_db_error() {
		global $wpdb;
		$this->drop_tables();
		$errors = array();
		add_action(
			'wp_db_error',
			static function () use ( &$errors ) {
				$errors[] = 1;
			}
		);
		$wpdb->last_error = '';
		$this->assertSame( 0, $this->make() );
		$this->assertFalse( $this->repo->set_token_hash( 1, 'x' ) );
		$this->assertNull( $this->repo->find( 1 ) );
		$this->assertNull( $this->repo->find_by_user( 1 ) );
		$this->assertFalse( $this->repo->spend( 1, 2000 ) );
		$this->assertFalse( $this->repo->set_state( 1, 'used' ) );
		$this->assertSame( array(), $this->repo->page( 20, 1 ) );
		$this->assertSame( 0, $this->repo->count() );
		$this->assertSame( array(), $this->repo->user_ids_of_live_links() );
		$this->assertSame( array(), $errors );
	}
}
