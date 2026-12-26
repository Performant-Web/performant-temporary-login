<?php
/**
 * ExpiryCleaner (SPEC §8 F3, §6.4, §10).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\ExpiryCleaner;
use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * The hourly cleanup run.
 */
class CleanerTest extends LinkTestCase {

	private function cleaner(): ExpiryCleaner {
		return new ExpiryCleaner( $this->repo, new UserRemover( $this->repo ) );
	}

	/**
	 * A temporary user with a link.
	 *
	 * @param int $expires_at Expiry.
	 * @param int $creator    Creator id.
	 * @return array{0:int,1:int} Link id, user id.
	 */
	private function temp( int $expires_at, int $creator ): array {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => $creator,
				'expires_at' => $expires_at,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		return array( $link, $user );
	}

	public function test_a_run_handles_fifty_earliest_and_later_runs_finish() {
		$admin = $this->admin()->ID;
		$links = array();
		for ( $i = 0; $i < 120; $i++ ) {
			// Later ids expire earlier, so order by expires_at differs from order by id.
			$links[] = $this->temp( 2000 + ( $i % 60 ), $admin );
		}
		$expected = $links;
		usort(
			$expected,
			fn( $a, $b ) => array( $this->repo->find( $a[0] )->expires_at, $a[0] ) <=> array( $this->repo->find( $b[0] )->expires_at, $b[0] )
		);

		$this->assertSame( 50, $this->cleaner()->run( 10000 ) );
		foreach ( $expected as $n => $pair ) {
			$done = $n < 50;
			$this->assertSame( $done, ! get_userdata( $pair[1] ), "position $n" );
			$this->assertSame( $done ? 'expired' : 'active', $this->repo->find( $pair[0] )->state );
		}
		$this->assertSame( 50, $this->cleaner()->run( 10000 ) );
		$this->assertSame( 20, $this->cleaner()->run( 10000 ) );
		$this->assertSame( 0, $this->cleaner()->run( 10000 ) );
	}

	public function test_unexpired_link_is_untouched() {
		list( $link, $user ) = $this->temp( 20000, $this->admin()->ID );
		$this->assertSame( 0, $this->cleaner()->run( 10000 ) );
		$this->assertSame( 'active', $this->repo->find( $link )->state );
		$this->assertNotFalse( get_userdata( $user ) );
	}

	public function test_revoked_link_with_user_left_is_retried() {
		list( $link, $user ) = $this->temp( 20000, $this->admin()->ID );
		$this->repo->set_state( $link, 'revoked' );
		$this->assertSame( 1, $this->cleaner()->run( 10000 ) );
		$this->assertFalse( get_userdata( $user ) );
		$this->assertSame( 'revoked', $this->repo->find( $link )->state );
	}

	public function test_failed_removal_keeps_note_and_a_later_run_clears_it() {
		list( $link, $user ) = $this->temp( 2000, 999999 );
		// No creator and no administrator.
		foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
			$admin->set_role( 'subscriber' );
		}
		$this->assertSame( 1, $this->cleaner()->run( 10000 ) );
		$row = $this->repo->find( $link );
		$this->assertSame( 'expired', $row->state );
		$this->assertNotSame( '', $row->removal_note );
		$this->assertSame( array(), ( new \WP_User( $user ) )->roles );

		$this->admin();
		$this->assertSame( 1, $this->cleaner()->run( 10000 ) );
		$this->assertFalse( get_userdata( $user ) );
		$this->assertSame( '', $this->repo->find( $link )->removal_note );
		$this->assertSame( 0, $this->cleaner()->run( 10000 ) );
	}

	public function test_run_stops_before_the_next_link_after_twenty_seconds() {
		$admin = $this->admin()->ID;
		$pairs = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$pairs[] = $this->temp( 2000 + $i, $admin );
		}
		$ticks   = array( 100.0, 121.0 );
		$clock   = static function () use ( &$ticks ): float {
			return count( $ticks ) > 1 ? array_shift( $ticks ) : $ticks[0];
		};
		$cleaner = new ExpiryCleaner( $this->repo, new UserRemover( $this->repo ), $clock );

		$this->assertSame( 1, $cleaner->run( 10000 ) );
		$this->assertFalse( get_userdata( $pairs[0][1] ) );
		$this->assertSame( 'expired', $this->repo->find( $pairs[0][0] )->state );
		$this->assertNotFalse( get_userdata( $pairs[1][1] ) );
		$this->assertSame( 'active', $this->repo->find( $pairs[2][0] )->state );

		$this->assertSame( 2, $this->cleaner()->run( 10000 ) );
		$this->assertFalse( get_userdata( $pairs[2][1] ) );
	}

	public function test_multisite_users_kept_by_another_site_do_not_fill_the_batch() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; runs in the multisite PHPUnit pass.' );
		}
		$admin = $this->admin()->ID;
		$other = self::factory()->blog->create();
		for ( $i = 0; $i < 51; $i++ ) {
			list( $link, $user ) = $this->temp( 2000 + $i, $admin );
			add_user_to_blog( $other, $user, 'editor' );
			$this->repo->set_state( $link, 'revoked' );
		}
		$this->assertCount( 50, $this->repo->due_for_cleanup( 10000, 50 ) );
		$this->assertSame( 50, $this->cleaner()->run( 10000 ) );
		$this->assertSame( 1, $this->cleaner()->run( 10000 ) );
		$this->assertSame( array(), $this->repo->due_for_cleanup( 10000, 50 ) );

		list( $link ) = $this->temp( 3000, $admin );
		$this->repo->set_state( $link, 'revoked' );
		$due = $this->repo->due_for_cleanup( 10000, 50 );
		$this->assertCount( 1, $due );
		$this->assertSame( $link, $due[0]->id );
	}
}
