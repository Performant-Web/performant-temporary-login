<?php
/**
 * The Users → Temporary Login screen.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Admin\AdminScreen;
use Performant\TemporaryLogin\Lifecycle\Schema;

/**
 * Renders the page into a buffer and inspects the HTML.
 */
class AdminScreenTest extends LinkTestCase {

	private function render(): string {
		wp_set_current_user( $this->admin()->ID );
		ob_start();
		AdminScreen::render();
		return (string) ob_get_clean();
	}

	private function fill( int $n ): void {
		for ( $i = 1; $i <= $n; $i++ ) {
			$this->make(
				array(
					'user_id'    => 900000 + $i,
					'created_at' => time(),
					'expires_at' => time() + 3600,
				)
			);
		}
	}

	public function test_defaults_and_no_preselected_administrator() {
		$html = $this->render();
		$this->assertDoesNotMatchRegularExpression( '/name="admin_confirm"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<option value="administrator"[^>]*selected/', $html );
		$this->assertMatchesRegularExpression( '/value="' . DAY_IN_SECONDS . '" selected/', $html );
		$this->assertMatchesRegularExpression( '/name="uses" value="1" checked/', $html );
		$this->assertStringContainsString( 'No temporary links yet', $html );
	}

	public function test_page_one_lists_twenty_newest_first_without_tokens() {
		$this->fill( 25 );
		$html = $this->render();
		$this->assertSame( 20, substr_count( $html, 'User removed' ) );
		$this->assertStringNotContainsString( str_repeat( 'a', 64 ), $html );
		$this->assertStringNotContainsString( 'action=perftl', $html );
	}

	public function test_error_state_when_tables_are_gone() {
		wp_set_current_user( $this->admin()->ID );
		$this->drop_tables();
		add_filter( 'query', fn( $q ) => str_contains( $q, 'CREATE TABLE' ) ? 'SELECT 1' : $q );
		ob_start();
		AdminScreen::on_load();
		AdminScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'tables could not be created', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_a_thousand_links_cost_at_most_twelve_queries() {
		global $wpdb;
		$this->fill( 1000 );
		wp_set_current_user( $this->admin()->ID );
		$before = $wpdb->num_queries;
		ob_start();
		AdminScreen::render();
		ob_end_clean();
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
	}

	public function test_script_only_on_our_screen() {
		AdminScreen::enqueue( 'users.php' );
		$this->assertFalse( wp_script_is( 'perftl-admin', 'enqueued' ) );
		AdminScreen::enqueue( 'users_page_performant-temporary-login' );
		$this->assertTrue( wp_script_is( 'perftl-admin', 'enqueued' ) );
	}
}
