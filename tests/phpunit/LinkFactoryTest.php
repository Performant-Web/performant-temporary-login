<?php
/**
 * LinkFactory: validation, creation and rollback (SPEC §8 F1).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Token\TokenService;

/**
 * Covers LinkFactory.
 */
class LinkFactoryTest extends LinkTestCase {

	public function tear_down() {
		remove_role( 'perftl_limited' );
		remove_all_filters( 'perftl_redirect_paths' );
		parent::tear_down();
	}

	private function user( string $role ): \WP_User {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'subscriber' !== $role ) {
			grant_super_admin( $id ); // Only super admins hold create_users on multisite.
		}
		return new \WP_User( $id );
	}

	/** A user who may create users but holds fewer capabilities than an editor-plus-admin role. */
	private function limited_creator(): \WP_User {
		$caps = array(
			'read'          => true,
			'create_users'  => true,
			'promote_users' => true,
		);
		add_role( 'perftl_limited', 'Limited', $caps );
		return $this->user( 'perftl_limited' );
	}

	private function req( array $o = array() ): CreateRequest {
		$o = array_merge(
			array(
				'name'    => 'Helper',
				'role'    => 'editor',
				'expiry'  => DAY_IN_SECONDS,
				'uses'    => 1,
				'path'    => '',
				'confirm' => false,
			),
			$o
		);
		return new CreateRequest( $o['name'], $o['role'], $o['expiry'], $o['uses'], $o['path'], $o['confirm'] );
	}

	private function create( array $o = array(), ?\WP_User $by = null ) {
		return ( new LinkFactory( $this->repo ) )->create( $by ?? $this->user( 'administrator' ), $this->req( $o ) );
	}

	private function assert_refused( string $code, array $o = array(), ?\WP_User $by = null ): void {
		$by     = $by ?? $this->user( 'administrator' );
		$users  = count_users()['total_users'];
		$links  = $this->repo->count();
		$result = ( new LinkFactory( $this->repo ) )->create( $by, $this->req( $o ) );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $users, count_users()['total_users'] );
		$this->assertSame( $links, $this->repo->count() );
	}

	public function test_creates_user_and_link() {
		$before = time();
		$result = $this->create();
		$this->assertIsArray( $result );

		$user = new \WP_User( $result['user_id'] );
		$this->assertMatchesRegularExpression( '/^perftl-[a-z0-9]{12}$/', $user->user_login );
		$this->assertSame( array( 'editor' ), $user->roles );
		$this->assertSame( 'Helper', $user->display_name );
		$this->assertSame( (string) $result['link_id'], (string) get_user_meta( $user->ID, LinkRepository::USER_META, true ) );

		$link = $this->repo->find( $result['link_id'] );
		$this->assertSame( 1, $link->uses_allowed );
		$this->assertSame( 86400, $link->expires_at - $link->created_at );
		$this->assertGreaterThanOrEqual( $before, $link->created_at );

		$this->assertStringContainsString( 'wp-login.php', $result['url'] );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'perftl', $query['action'] );
		$parsed = TokenService::parse( $query['t'] );
		$this->assertNotNull( $parsed );
		$this->assertSame( $result['link_id'], $parsed['id'] );
		$this->assertSame( hash( 'sha256', $parsed['secret'] ), $link->token_hash );
	}

	public function test_non_holder_role_names_the_role() {
		$this->assert_refused( 'perftl_role', array( 'role' => 'editor' ), $this->limited_creator() );
		$result = $this->create( array( 'role' => 'editor' ), $this->limited_creator() );
		$this->assertStringContainsString( 'Editor', $result->get_error_message() );
	}

	public function test_each_check_refuses() {
		$this->assert_refused( 'perftl_admin_confirm', array( 'role' => 'administrator' ) );
		$this->assert_refused( 'perftl_expiry', array( 'expiry' => 3599 ) );
		$this->assert_refused( 'perftl_expiry', array( 'expiry' => 14 * DAY_IN_SECONDS + 1 ) );
		$this->assert_refused( 'perftl_uses', array( 'uses' => 2 ) );
		$this->assert_refused( 'perftl_name_empty', array( 'name' => '  ' ) );
		$this->assert_refused( 'perftl_name_long', array( 'name' => str_repeat( 'a', 251 ) ) );
		$this->assert_refused( 'perftl_redirect', array( 'path' => '//evil.test/x' ) );
		$this->assert_refused( 'perftl_redirect', array( 'path' => 'https://evil.test/' ) );
		$this->assert_refused( 'perftl_redirect', array( 'path' => '/a\\b' ) );
		$this->assert_refused( 'perftl_forbidden', array(), $this->user( 'subscriber' ) );
	}

	public function test_administrator_with_confirmation_and_boundaries_pass() {
		$confirmed = array(
			'role'    => 'administrator',
			'confirm' => true,
		);
		$this->assertIsArray( $this->create( $confirmed ) );
		$this->assertIsArray( $this->create( array( 'expiry' => 3600 ) ) );
		$longest = array(
			'expiry' => 14 * DAY_IN_SECONDS,
			'uses'   => 0,
		);
		$this->assertIsArray( $this->create( $longest ) );
		$this->assertIsArray( $this->create( array( 'name' => str_repeat( 'a', 250 ) ) ) );
	}

	public function test_temporary_user_creator_is_refused() {
		$temp = $this->user( 'administrator' );
		add_user_meta( $temp->ID, LinkRepository::USER_META, 7, true );
		$this->assert_refused( 'perftl_forbidden', array(), $temp );
	}

	public function test_markup_in_name_is_stripped() {
		$result = $this->create( array( 'name' => '<b>Bob</b><script>x</script>' ) );
		$this->assertStringNotContainsString( '<', ( new \WP_User( $result['user_id'] ) )->display_name );
	}

	/**
	 * Runs in its own process because the constant cannot be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_lowers_the_maximum() {
		define( 'PERFTL_MAX_EXPIRY_DAYS', 2 );
		$this->assert_refused( 'perftl_expiry', array( 'expiry' => 3 * DAY_IN_SECONDS ) );
		$this->assertIsArray( $this->create( array( 'expiry' => 2 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Runs in its own process because the constant cannot be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_never_raises_the_maximum() {
		define( 'PERFTL_MAX_EXPIRY_DAYS', 30 );
		$this->assertIsArray( $this->create( array( 'expiry' => 14 * DAY_IN_SECONDS ) ) );
		$this->assert_refused( 'perftl_expiry', array( 'expiry' => 15 * DAY_IN_SECONDS ) );
	}

	public function test_redirect_paths_filter() {
		add_filter(
			'perftl_redirect_paths',
			static function () {
				return array( '/wp-admin/' );
			}
		);
		$this->assert_refused( 'perftl_redirect', array( 'path' => '/shop/' ) );
		$this->assertIsArray( $this->create( array( 'path' => '/wp-admin/edit.php' ) ) );
		remove_all_filters( 'perftl_redirect_paths' );
	}

	public function test_refused_email_is_retried_with_invalid_address() {
		$calls = 0;
		$admin = $this->user( 'administrator' );
		$taken = 'taken@example.org';
		self::factory()->user->create( array( 'user_email' => $taken ) );
		add_filter(
			'pre_user_email',
			static function ( $email ) use ( &$calls, $taken ) {
				return 1 === ++$calls ? $taken : $email;
			}
		);
		$result = $this->create( array(), $admin );
		$this->assertIsArray( $result );
		$this->assertStringEndsWith( '@temporary-login.invalid', ( new \WP_User( $result['user_id'] ) )->user_email );
	}

	public function test_row_failure_leaves_no_user() {
		global $wpdb;
		$users = count_users()['total_users'];
		$admin = $this->user( 'administrator' );
		++$users;
		$wpdb->query( 'DROP TABLE ' . \Performant\TemporaryLogin\Lifecycle\Schema::current_tables()['links'] ); // phpcs:ignore WordPress.DB
		$result = ( new LinkFactory( $this->repo ) )->create( $admin, $this->req() );
		$this->assertWPError( $result );
		$this->assertSame( 'perftl_create_failed', $result->get_error_code() );
		$this->assertSame( $users, count_users()['total_users'] );
	}
}
