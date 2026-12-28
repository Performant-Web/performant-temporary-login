<?php
/**
 * The keep-data option and its tick box (SPEC §14).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\KeepData;
use WP_UnitTestCase;

/**
 * The handler is called directly; the redirect and wp_die are caught as exceptions.
 */
class KeepDataTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ), 1, 2 );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	public function catch_redirect( $location, $status ) {
		throw new \RuntimeException( 'redirect:' . $status . ':' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function die_handler( $message, $title = '', $args = array() ) {
		throw new \RuntimeException( 'die:' . ( $args['response'] ?? 500 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Post the tick box and return what the handler threw.
	 *
	 * @param bool $ticked Whether the box is ticked.
	 * @param bool $nonce  Whether to send a valid nonce.
	 */
	private function post( bool $ticked, bool $nonce = true ): string {
		$post = $ticked ? array( 'keep_data' => '1' ) : array();
		if ( $nonce ) {
			$post['_wpnonce'] = wp_create_nonce( KeepData::ACTION );
		}
		$_POST    = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$_REQUEST = $post;
		try {
			KeepData::handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'none';
	}

	private function allowed_user(): void {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	public function test_it_is_off_by_default() {
		$this->assertFalse( KeepData::is_on() );
	}

	public function test_ticking_saves_it_and_unticking_removes_the_option() {
		$this->allowed_user();

		$this->assertStringStartsWith( 'redirect:303:', $this->post( true ) );
		$this->assertTrue( KeepData::is_on() );
		$this->assertStringContainsString( 'perftl_notice=keep_saved', $this->post( false ) );
		$this->assertFalse( KeepData::is_on() );
		$this->assertFalse( get_option( KeepData::OPTION ) );
	}

	public function test_the_option_is_not_autoloaded() {
		global $wpdb;
		$this->allowed_user();
		$this->post( true );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", KeepData::OPTION ) ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	public function test_a_user_without_the_capability_gets_403_and_nothing_changes() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'die:403', $this->post( true ) );
		$this->assertFalse( KeepData::is_on() );
	}

	public function test_a_missing_nonce_changes_nothing() {
		$this->allowed_user();
		$this->assertSame( 'die:403', $this->post( true, false ) );
		$this->assertFalse( KeepData::is_on() );
	}

	public function test_the_box_shows_the_saved_state_with_a_nonce() {
		$this->allowed_user();
		ob_start();
		KeepData::render();
		$off = ob_get_clean();
		$this->assertStringContainsString( 'name="keep_data"', $off );
		$this->assertStringContainsString( 'name="_wpnonce"', $off );
		$this->assertStringContainsString( 'value="perftl_keep_data"', $off );
		$this->assertDoesNotMatchRegularExpression( '/name="keep_data"[^>]*checked/', $off );

		update_option( KeepData::OPTION, '1', false );
		ob_start();
		KeepData::render();
		$this->assertMatchesRegularExpression( '/name="keep_data"[^>]*checked/', ob_get_clean() );
	}
}
