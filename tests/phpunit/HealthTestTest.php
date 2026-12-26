<?php
/**
 * HealthTest: the Site Health warning for a temporary user left behind (SPEC §6.4, §7, §8 F3).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Health\HealthTest;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * Site Health reports a temporary user left behind until it is removed.
 */
class HealthTestTest extends LinkTestCase {

	private function result(): array {
		return ( new HealthTest( $this->repo ) )->result();
	}

	/**
	 * A revoked link whose user cannot be removed while there is no administrator to give posts to.
	 *
	 * @param string $login Login name for the temporary user.
	 * @return array{0:int,1:int} Link id, user id.
	 */
	private function left_behind( string $login = '' ): array {
		$user = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => '' === $login ? 'perftl_' . wp_generate_password( 8, false ) : $login,
			)
		);
		$link = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => 999999,
				'expires_at' => 20000,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		$this->repo->set_state( $link, LinkRepository::STATE_REVOKED );
		return array( $link, $user );
	}

	private function no_administrators(): void {
		foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
			$admin->set_role( 'subscriber' );
		}
	}

	public function test_no_links_is_good() {
		$result = $this->result();
		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'perftl_left_behind', $result['test'] );
		$this->assertSame( 'blue', $result['badge']['color'] );
	}

	public function test_user_left_behind_after_failed_removal_is_reported_without_their_identity() {
		$this->no_administrators();
		list( $link, $user ) = $this->left_behind( 'perftl_secret_login' );
		wp_update_user(
			array(
				'ID'           => $user,
				'user_email'   => 'perftl-secret@example.test',
				'display_name' => 'PerftlSecretName',
			)
		);
		( new UserRemover( $this->repo ) )->remove( $this->repo->find( $link ) );

		$result = $this->result();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'orange', $result['badge']['color'] );
		$this->assertStringContainsString( 'Link #' . $link, $result['description'] );
		$this->assertStringContainsString( 'No administrator to give the posts to.', $result['description'] );
		$this->assertStringNotContainsString( 'perftl_secret_login', $result['description'] );
		$this->assertStringNotContainsString( 'perftl-secret@example.test', $result['description'] );
		$this->assertStringNotContainsString( 'PerftlSecretName', $result['description'] );
	}

	public function test_a_later_successful_removal_makes_it_good_again() {
		$this->no_administrators();
		list( $link ) = $this->left_behind();

		$remover = new UserRemover( $this->repo );
		$remover->remove( $this->repo->find( $link ) );
		$this->assertSame( 'recommended', $this->result()['status'] );

		$this->admin();
		$this->assertTrue( $remover->remove( $this->repo->find( $link ) ) );
		$this->assertSame( 'good', $this->result()['status'] );
	}

	public function test_expired_link_whose_user_is_gone_is_good() {
		list( $link, $user ) = $this->left_behind();
		$this->repo->set_state( $link, LinkRepository::STATE_EXPIRED );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user );
		$this->assertSame( 'good', $this->result()['status'] );
	}

	public function test_active_link_past_expiry_is_good() {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link = $this->make(
			array(
				'user_id'    => $user,
				'expires_at' => 1000,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		$this->assertSame( 'good', $this->result()['status'] );
	}

	public function test_description_lists_at_most_five_links() {
		$this->no_administrators();
		for ( $i = 0; $i < 6; $i++ ) {
			$this->left_behind();
		}
		$result = $this->result();
		$this->assertStringContainsString( '6 temporary login users were not removed', $result['label'] );
		$this->assertSame( 5, substr_count( $result['description'], 'Link #' ) );
	}

	public function test_missing_tables_are_reported() {
		$this->drop_tables();
		$result = $this->result();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'tables are missing', $result['label'] );
	}

	public function test_query_budget_is_two() {
		global $wpdb;
		$this->no_administrators();
		$this->left_behind();
		$before = $wpdb->num_queries;
		$this->result();
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
	}

	public function test_multisite_user_still_on_another_site_is_not_counted() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; runs in the multisite PHPUnit pass.' );
		}
		list( , $user ) = $this->left_behind();

		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $user, 'editor' );
		remove_user_from_blog( $user, get_current_blog_id() );
		$this->assertSame( 'good', $this->result()['status'] );
	}

	public function test_is_registered_as_a_direct_site_health_test() {
		$tests = HealthTest::add_to( array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'perftl_left_behind', $tests['direct'] );
		$this->assertIsCallable( $tests['direct']['perftl_left_behind']['test'] );
	}
}
