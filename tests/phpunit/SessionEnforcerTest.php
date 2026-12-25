<?php
/**
 * SessionEnforcer: a temporary user is signed out on any request once the link is not live (SPEC §6.2).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Session\SessionEnforcer;

/**
 * Covers the determine_current_user check and the cookie cap.
 */
class SessionEnforcerTest extends LinkTestCase {

	/**
	 * Enforcer under test.
	 *
	 * @var SessionEnforcer
	 */
	private SessionEnforcer $enforcer;

	public function set_up() {
		parent::set_up();
		$this->enforcer = new SessionEnforcer( $this->repo );
	}

	/**
	 * Make a temporary user with a live link and one session.
	 *
	 * @param array<string,mixed> $over Link field overrides.
	 * @return array{0:int,1:int} User id and link id.
	 */
	private function temp( array $over = array() ): array {
		$user   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$fields = array_merge(
			array(
				'user_id'    => $user,
				'expires_at' => time() + 3600,
			),
			$over
		);
		$link   = $this->make( $fields );
		update_user_meta( $user, LinkRepository::USER_META, $link );
		\WP_Session_Tokens::get_instance( $user )->create( time() + 3600 );
		return array( $user, $link );
	}

	private function check( int $user ) {
		return ( new SessionEnforcer( $this->repo ) )->filter_current_user( $user );
	}

	private function assert_signed_out( int $user ): void {
		$this->assertSame( 0, $this->check( $user ) );
		$this->assertSame( array(), \WP_Session_Tokens::get_instance( $user )->get_all() );
	}

	public function test_live_link_keeps_user_and_sessions() {
		list( $user ) = $this->temp();
		$this->assertSame( $user, $this->check( $user ) );
		$this->assertCount( 1, \WP_Session_Tokens::get_instance( $user )->get_all() );
	}

	public function test_expired_link_signs_out() {
		list( $user, $link ) = $this->temp();
		global $wpdb;
		$wpdb->update( \Performant\TemporaryLogin\Lifecycle\Schema::current_tables()['links'], array( 'expires_at' => time() - 1 ), array( 'id' => $link ) ); // phpcs:ignore WordPress.DB
		$this->assert_signed_out( $user );
	}

	public function test_revoked_link_signs_out() {
		list( $user, $link ) = $this->temp();
		$this->repo->set_state( $link, LinkRepository::STATE_REVOKED );
		$this->assert_signed_out( $user );
	}

	public function test_deleted_row_signs_out() {
		list( $user, $link ) = $this->temp();
		global $wpdb;
		$wpdb->delete( \Performant\TemporaryLogin\Lifecycle\Schema::current_tables()['links'], array( 'id' => $link ) ); // phpcs:ignore WordPress.DB
		$this->assert_signed_out( $user );
	}

	public function test_used_one_use_link_stays_signed_in() {
		list( $user, $link ) = $this->temp();
		$this->assertTrue( $this->repo->spend( $link, time() ) );
		$this->assertSame( 'used', $this->repo->find( $link )->state );
		$this->assertSame( $user, $this->check( $user ) );
	}

	public function test_registered_filter_applies_on_each_request_kind() {
		list( $user, $link ) = $this->temp();
		$this->enforcer->register();
		$this->repo->set_state( $link, LinkRepository::STATE_REVOKED );
		wp_set_current_user( 0 );
		add_filter( 'determine_current_user', static fn() => $user, 20 );
		$this->assertSame( 0, apply_filters( 'determine_current_user', false ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_filters( 'determine_current_user' );
		remove_filter( 'determine_current_user', array( $this->enforcer, 'filter_current_user' ), 100 );
		remove_filter( 'auth_cookie_expiration', array( $this->enforcer, 'filter_cookie_expiration' ), 100 );
	}

	public function test_rest_request_by_expired_user_is_user_zero() {
		list( $user, $link ) = $this->temp();
		$this->enforcer->register();
		$this->repo->set_state( $link, LinkRepository::STATE_REVOKED );
		wp_set_current_user( 0 );
		add_filter( 'determine_current_user', static fn() => $user, 20 );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 0, get_current_user_id() );
		remove_all_filters( 'determine_current_user' );
		remove_all_filters( 'auth_cookie_expiration' );
	}

	public function test_non_temporary_admin_unchanged_and_no_queries() {
		global $wpdb;
		$admin = $this->admin()->ID;
		get_user_meta( $admin );
		$before = $wpdb->num_queries;
		$this->assertSame( $admin, $this->check( $admin ) );
		$this->assertSame( 0, $wpdb->num_queries - $before );
	}

	public function test_temporary_user_request_adds_at_most_two_queries() {
		global $wpdb;
		list( $user ) = $this->temp();
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->check( $user );
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
	}

	public function test_cookie_is_capped_to_link_expiry() {
		list( $user ) = $this->temp();
		$this->assertLessThanOrEqual( 3600, $this->enforcer->filter_cookie_expiration( 2 * DAY_IN_SECONDS, $user, false ) );
		$this->assertGreaterThan( 0, $this->enforcer->filter_cookie_expiration( 2 * DAY_IN_SECONDS, $user, false ) );
		$admin = $this->admin()->ID;
		$this->assertSame( 172800, $this->enforcer->filter_cookie_expiration( 172800, $admin, false ) );
	}
}
