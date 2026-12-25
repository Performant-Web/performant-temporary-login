<?php
/**
 * The create handler on admin-post.php (SPEC §8 F1).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Admin\CreateHandler;

/**
 * The create handler, posted to the handler directly; redirects and wp_die are caught as exceptions.
 */
class AdminPostTest extends LinkTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ), 1, 2 );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
	}

	public function catch_redirect( $location, $status ) {
		throw new \RuntimeException( 'redirect:' . $status . ':' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function die_handler( $message, $title = '', $args = array() ) {
		throw new \RuntimeException( 'die:' . ( $args['response'] ?? 500 ) . ':' . $message ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Run the handler and return its exception message.
	 *
	 * @param array<string,string> $data  Posted fields.
	 * @param bool                 $nonce Whether to add a valid nonce.
	 */
	private function post( array $data, bool $nonce = true ): string {
		$defaults = array(
			'request_id' => wp_generate_uuid4(),
			'name'       => 'Helper',
			'role'       => 'editor',
			'expiry'     => (string) DAY_IN_SECONDS,
			'uses'       => '1',
		);
		$post     = $data + $defaults;
		if ( $nonce ) {
			$post['_wpnonce'] = wp_create_nonce( 'perftl_create' );
		}
		$_POST    = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$_REQUEST = $post;
		try {
			( new CreateHandler() )->handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'none';
	}

	private function links(): int {
		return $this->repo->count();
	}

	public function test_valid_post_shows_link_once_with_no_store() {
		wp_set_current_user( $this->admin()->ID );
		$out = $this->post( array() );
		$this->assertStringStartsWith( 'die:200:', $out );
		$this->assertSame( 1, substr_count( $out, 'action=perftl&#038;t=' ) + substr_count( $out, 'action=perftl&amp;t=' ) + substr_count( $out, 'action=perftl&t=' ) );
		$this->assertStringContainsString( 'no-store', wp_get_nocache_headers()['Cache-Control'] );
		$this->assertSame( 1, $this->links() );
	}

	public function test_administrator_needs_the_tick() {
		wp_set_current_user( $this->admin()->ID );
		$this->assertStringContainsString( 'perftl_error=admin_confirm', $this->post( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 0, $this->links() );
		$tick = array(
			'role'          => 'administrator',
			'admin_confirm' => '1',
		);
		$this->assertStringStartsWith( 'die:200:', $this->post( $tick ) );
		$this->assertSame( 1, $this->links() );
	}

	public function test_forged_role_redirects_with_the_slug() {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		add_role(
			'perftl_super',
			'Super',
			array(
				'read'           => true,
				'perftl_missing' => true,
			)
		);
		wp_set_current_user( $id );
		$out = $this->post( array( 'role' => 'perftl_super' ) );
		$this->assertStringContainsString( 'perftl_error=role', $out );
		$this->assertStringContainsString( 'perftl_role=perftl_super', $out );
		$this->assertSame( 0, $this->links() );
		remove_role( 'perftl_super' );
	}

	public function test_bad_nonce_subscriber_and_editor_get_403() {
		wp_set_current_user( $this->admin()->ID );
		$this->assertStringStartsWith( 'die:403:', $this->post( array(), false ) );
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertStringStartsWith( 'die:403:', $this->post( array() ), $role );
		}
		$this->assertSame( 0, $this->links() );
	}

	public function test_same_request_id_creates_nothing_the_second_time() {
		wp_set_current_user( $this->admin()->ID );
		$this->post( array( 'request_id' => 'abc-123' ) );
		$out = $this->post( array( 'request_id' => 'abc-123' ) );
		$this->assertStringContainsString( 'redirect:303:', $out );
		$this->assertStringContainsString( 'perftl_error=duplicate', $out );
		$this->assertSame( 1, $this->links() );
	}
}
