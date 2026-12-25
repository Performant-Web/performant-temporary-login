<?php
/**
 * AccessLimiter: a temporary user cannot manage users or links, use application passwords,
 * or sign in or reset with a password, whatever their role (SPEC §6.5).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Session\AccessLimiter;
use WP_UnitTestCase;

/**
 * Uses an administrator so every refused power is one the role would otherwise grant.
 */
class AccessLimiterTest extends WP_UnitTestCase {

	private const PASSWORD = 'known-password-123';

	/**
	 * Capabilities a temporary user is refused, with no object id.
	 *
	 * @var string[]
	 */
	private const CAPS = array(
		'create_users',
		'add_users',
		'edit_users',
		'promote_users',
		'delete_users',
		'remove_users',
		'manage_network_users',
	);

	/**
	 * Meta capabilities checked against a user id: true means the temporary user's own id.
	 *
	 * @var array<string,bool>
	 */
	private const USER_CAPS = array(
		'edit_user'            => true,
		'promote_user'         => false,
		'delete_user'          => false,
		'remove_user'          => false,
		'create_app_password'  => true,
		'list_app_passwords'   => true,
		'delete_app_passwords' => true,
		'read_app_password'    => true,
		'edit_app_password'    => true,
		'delete_app_password'  => true,
	);

	public function set_up() {
		parent::set_up();
		AccessLimiter::register();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	private function admin( bool $temporary ): int {
		$id = self::factory()->user->create(
			array(
				'role'      => 'administrator',
				'user_pass' => self::PASSWORD,
			)
		);
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		if ( $temporary ) {
			update_user_meta( $id, LinkRepository::USER_META, 7 );
		}
		return $id;
	}

	/**
	 * Every listed check for a user, keyed by capability.
	 *
	 * @param int $user User id.
	 * @return array<string,bool>
	 */
	private function checks( int $user ): array {
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$out   = array();
		foreach ( self::CAPS as $cap ) {
			$out[ $cap ] = user_can( $user, $cap );
		}
		foreach ( self::USER_CAPS as $cap => $own ) {
			$out[ $cap ] = user_can( $user, $cap, $own ? $user : $other, 'abc' );
		}
		return $out;
	}

	public function test_temporary_user_is_refused_every_user_and_app_password_cap() {
		$user = $this->admin( true );
		$this->assertTrue( AccessLimiter::is_temporary( $user ) );
		foreach ( $this->checks( $user ) as $cap => $can ) {
			$this->assertFalse( $can, $cap );
		}
		$this->assertTrue( user_can( $user, 'manage_options' ) );
	}

	public function test_same_user_without_marker_keeps_every_cap() {
		$user = $this->admin( false );
		$this->assertFalse( AccessLimiter::is_temporary( $user ) );
		foreach ( $this->checks( $user ) as $cap => $can ) {
			// A single-site Administrator role has no network caps to lose.
			if ( 'manage_network_users' !== $cap || is_multisite() ) {
				$this->assertTrue( $can, $cap );
			}
		}
	}

	public function test_application_passwords_unavailable() {
		$this->assertFalse( wp_is_application_passwords_available_for_user( get_userdata( $this->admin( true ) ) ) );
		$this->assertTrue( wp_is_application_passwords_available_for_user( get_userdata( $this->admin( false ) ) ) );
	}

	public function test_password_sign_in_blocked() {
		$user   = get_userdata( $this->admin( true ) );
		$result = wp_authenticate( $user->user_login, self::PASSWORD );
		$this->assertWPError( $result );
		$this->assertSame( 'perftl_password_blocked', $result->get_error_code() );

		$normal = get_userdata( $this->admin( false ) );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( $normal->user_login, self::PASSWORD ) );
	}

	public function test_password_reset_blocked() {
		$this->assertWPError( get_password_reset_key( get_userdata( $this->admin( true ) ) ) );
		$this->assertIsString( get_password_reset_key( get_userdata( $this->admin( false ) ) ) );
	}

	public function test_no_query_for_guest_or_normal_admin() {
		global $wpdb;
		$admin = get_userdata( $this->admin( false ) );
		$error = new \WP_Error();
		$this->assertSame( $admin, AccessLimiter::filter_authenticate( $admin ) );
		$this->assertTrue( AccessLimiter::filter_password_reset( true, $admin->ID ) );

		$before = $wpdb->num_queries;
		foreach ( array( 0, $admin->ID ) as $id ) {
			$this->assertSame( array( 'x' ), AccessLimiter::filter_meta_cap( array( 'x' ), 'edit_user', $id, array( $id ) ) );
			$this->assertTrue( AccessLimiter::filter_password_reset( true, $id ) );
		}
		$this->assertTrue( AccessLimiter::filter_app_passwords( true, $admin ) );
		$this->assertSame( $admin, AccessLimiter::filter_authenticate( $admin ) );
		$this->assertSame( $error, AccessLimiter::filter_authenticate( $error ) );
		$this->assertNull( AccessLimiter::filter_authenticate( null ) );
		$this->assertSame( 0, $wpdb->num_queries - $before );
	}
}
