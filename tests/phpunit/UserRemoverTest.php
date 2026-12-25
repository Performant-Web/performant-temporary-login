<?php
/**
 * UserRemover (SPEC §6.4, §6.6, §15.4).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * Removing a temporary user.
 */
class UserRemoverTest extends LinkTestCase {

	/**
	 * Make an editor with a marked link.
	 *
	 * @param int $creator Creator id.
	 * @return array{0:int,1:int} Link id, user id.
	 */
	private function temp_user( int $creator ): array {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		return array( $this->marked_link( $user, $creator ), $user );
	}

	private function lowest_admin(): int {
		$args = array(
			'role'    => 'administrator',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'number'  => 1,
			'fields'  => 'ID',
		);
		return (int) get_users( $args )[0];
	}

	private function drop_user( int $id ): void {
		if ( is_multisite() ) {
			wpmu_delete_user( $id );
		} else {
			wp_delete_user( $id );
		}
		clean_user_cache( $id );
	}

	private function remove( int $link_id ) {
		return ( new UserRemover( $this->repo ) )->remove( $this->repo->find( $link_id ) );
	}

	public function test_removes_user_and_gives_posts_to_creator() {
		$creator           = $this->admin()->ID;
		list( $link, $id ) = $this->temp_user( $creator );
		$posts             = self::factory()->post->create_many( 2, array( 'post_author' => $id ) );
		$token             = \WP_Session_Tokens::get_instance( $id )->create( time() + 3600 );

		$this->assertTrue( $this->remove( $link ) );

		$this->assertFalse( get_userdata( $id ) );
		foreach ( $posts as $post ) {
			$this->assertSame( $creator, (int) get_post( $post )->post_author );
		}
		$this->assertFalse( \WP_Session_Tokens::get_instance( $id )->verify( $token ) );
		$this->assertSame( '', $this->repo->find( $link )->removal_note );
	}

	public function test_creator_gone_gives_posts_to_lowest_id_administrator() {
		$creator = self::factory()->user->create( array( 'role' => 'administrator' ) );

		list( $link, $id ) = $this->temp_user( $creator );
		$post              = self::factory()->post->create( array( 'post_author' => $id ) );
		$this->drop_user( $creator );
		$this->assertFalse( get_userdata( $creator ) );

		$lowest = $this->lowest_admin();
		$this->assertTrue( $this->remove( $link ) );
		$this->assertSame( $lowest, (int) get_post( $post )->post_author );
	}

	public function test_no_target_keeps_roleless_user_and_notes_reason() {
		list( $link, $id ) = $this->temp_user( 999999 );
		$admins            = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		foreach ( $admins as $admin ) {
			( new \WP_User( $admin ) )->set_role( 'subscriber' );
		}

		$result = $this->remove( $link );

		$this->assertWPError( $result );
		$this->assertSame( 'perftl_remove_failed', $result->get_error_code() );
		$this->assertNotFalse( get_userdata( $id ) );
		$this->assertSame( array(), ( new \WP_User( $id ) )->roles );
		$this->assertSame( 'No administrator to give the posts to.', $this->repo->find( $link )->removal_note );
	}

	public function test_user_without_marker_or_with_other_marker_is_untouched() {
		$creator = $this->admin()->ID;
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$post    = self::factory()->post->create( array( 'post_author' => $user ) );
		$link    = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => $creator,
			)
		);

		foreach ( array( 'none', 'other' ) as $case ) {
			if ( 'other' === $case ) {
				add_user_meta( $user, LinkRepository::USER_META, $link + 1, true );
			}
			$result = $this->remove( $link );
			$this->assertWPError( $result );
			$this->assertSame( 'perftl_not_ours', $result->get_error_code() );
			$this->assertSame( array( 'editor' ), ( new \WP_User( $user ) )->roles );
			$this->assertSame( $user, (int) get_post( $post )->post_author );
		}
	}

	public function test_user_already_gone_is_success() {
		list( $link, $id ) = $this->temp_user( $this->admin()->ID );
		$this->drop_user( $id );
		$this->assertTrue( $this->remove( $link ) );
	}

	public function test_multisite_user_on_another_site_keeps_network_account() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; runs in the multisite PHPUnit pass.' );
		}
		$creator           = $this->admin()->ID;
		list( $link, $id ) = $this->temp_user( $creator );
		$other             = self::factory()->blog->create();
		add_user_to_blog( $other, $id, 'editor' );
		$post = self::factory()->post->create( array( 'post_author' => $id ) );

		$this->assertTrue( $this->remove( $link ) );

		$this->assertNotFalse( get_userdata( $id ) );
		$this->assertFalse( is_user_member_of_blog( $id, get_current_blog_id() ) );
		$this->assertTrue( is_user_member_of_blog( $id, $other ) );
		$this->assertSame( $creator, (int) get_post( $post )->post_author );
	}
}
