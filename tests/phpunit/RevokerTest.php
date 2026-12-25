<?php
/**
 * Revoker (SPEC §8 F4, §6.2, §7).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Links\Revoker;

/**
 * Revoking one link, or every live link.
 */
class RevokerTest extends LinkTestCase {

	private function revoker(): Revoker {
		return new Revoker( $this->repo, new UserRemover( $this->repo ) );
	}

	/**
	 * A live temporary user with a link that expires in an hour.
	 *
	 * @return array{0:int,1:int} Link id, user id.
	 */
	private function live_temp_user(): array {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => $this->admin()->ID,
				'expires_at' => time() + HOUR_IN_SECONDS,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		return array( $link, $user );
	}

	public function test_revoke_destroys_sessions_and_removes_user() {
		list( $link, $user ) = $this->live_temp_user();
		$token               = \WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS );

		$this->assertTrue( $this->revoker()->revoke( $link ) );

		$this->assertSame( LinkRepository::STATE_REVOKED, $this->repo->find( $link )->state );
		$this->assertFalse( \WP_Session_Tokens::get_instance( $user )->verify( $token ) );
		$this->assertFalse( get_userdata( $user ) );
	}

	public function test_revoking_again_or_unknown_id_is_refused() {
		list( $link ) = $this->live_temp_user();
		$this->assertTrue( $this->revoker()->revoke( $link ) );

		$again = $this->revoker()->revoke( $link );
		$this->assertWPError( $again );
		$this->assertSame( 'perftl_not_live', $again->get_error_code() );

		$unknown = $this->revoker()->revoke( $link + 100 );
		$this->assertWPError( $unknown );
		$this->assertSame( 'perftl_no_link', $unknown->get_error_code() );
	}

	public function test_expired_link_is_not_live_and_is_left_alone() {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->make(
			array(
				'user_id'    => $user,
				'expires_at' => time() - 10,
			)
		);

		$result = $this->revoker()->revoke( $link );

		$this->assertWPError( $result );
		$this->assertSame( 'perftl_not_live', $result->get_error_code() );
		$this->assertSame( LinkRepository::STATE_ACTIVE, $this->repo->find( $link )->state );
	}

	public function test_revoke_all_revokes_only_live_links_and_counts_them() {
		$live = array();
		for ( $i = 0; $i < 3; $i++ ) {
			list( $link ) = $this->live_temp_user();
			$live[]       = $link;
		}
		$expired = $this->make(
			array(
				'user_id'    => self::factory()->user->create( array( 'role' => 'editor' ) ),
				'expires_at' => time() - 10,
			)
		);
		$revoked = $this->make( array( 'user_id' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		$this->repo->set_state( $revoked, LinkRepository::STATE_REVOKED, 'earlier' );

		$this->assertSame( 3, $this->revoker()->revoke_all() );

		foreach ( $live as $link ) {
			$this->assertSame( LinkRepository::STATE_REVOKED, $this->repo->find( $link )->state );
		}
		$this->assertSame( LinkRepository::STATE_ACTIVE, $this->repo->find( $expired )->state );
		$row = $this->repo->find( $revoked );
		$this->assertSame( array( LinkRepository::STATE_REVOKED, 'earlier' ), array( $row->state, $row->removal_note ) );
	}

	public function test_failed_removal_keeps_link_revoked_with_note() {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => 999999,
				'expires_at' => time() + HOUR_IN_SECONDS,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		foreach ( $admins as $admin ) {
			( new \WP_User( $admin ) )->set_role( 'subscriber' );
		}

		$this->assertTrue( $this->revoker()->revoke( $link ) );

		$row = $this->repo->find( $link );
		$this->assertSame( array( LinkRepository::STATE_REVOKED, 'No administrator to give the posts to.' ), array( $row->state, $row->removal_note ) );
		$this->assertNotFalse( get_userdata( $user ) );
	}
}
