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

	private function render_current(): void {
		ob_start();
		AdminScreen::render();
		ob_end_clean();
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

	/**
	 * Creates $n links, each for a real user named "Link 01" … "Link NN", inserted in that order.
	 *
	 * @param int $n How many links to create.
	 */
	private function fill_named( int $n ): void {
		for ( $i = 1; $i <= $n; $i++ ) {
			$user_id = self::factory()->user->create(
				array(
					'role'         => 'editor',
					'display_name' => sprintf( 'Link %02d', $i ),
				)
			);
			$this->make(
				array(
					'user_id'    => $user_id,
					'created_at' => time(),
					'expires_at' => time() + 3600,
				)
			);
		}
	}

	public function test_page_one_lists_twenty_newest_first_without_tokens() {
		$this->fill_named( 25 );
		$html = $this->render();
		$this->assertSame( 0, substr_count( $html, 'User removed' ), 'every row on page 1 resolves to its user' );
		$position = 0;
		for ( $i = 25; $i >= 6; $i-- ) {
			$found = strpos( $html, sprintf( 'Link %02d', $i ) );
			$this->assertNotFalse( $found, sprintf( 'Link %02d is on page 1', $i ) );
			$this->assertGreaterThan( $position, $found, sprintf( 'Link %02d comes after the newer links', $i ) );
			$position = $found;
		}
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertStringNotContainsString( sprintf( 'Link %02d', $i ), $html, sprintf( 'Link %02d is on page 2', $i ) );
		}
		$this->assertStringNotContainsString( str_repeat( 'a', 64 ), $html );
		$this->assertStringNotContainsString( 'action=perftl', $html );
	}

	public function test_revoked_row_with_note_shows_it() {
		$id = $this->make(
			array(
				'user_id'    => 900001,
				'expires_at' => time() + 3600,
			)
		);
		$this->repo->set_state( $id, 'revoked', 'No administrator <b>x</b>' );
		$html = $this->render();
		$this->assertStringContainsString( 'Revoked, user not removed: No administrator &lt;b&gt;x&lt;/b&gt;', $html );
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

	/**
	 * The option values of the Language select, and whether the hint shows.
	 *
	 * @return array{0:string[],1:string,2:bool}
	 */
	private function language_options(): array {
		$html = $this->render();
		preg_match( '/<select[^>]*id="perftl-locale".*?<\/select>/s', $html, $select );
		$this->assertNotEmpty( $select );
		preg_match_all( '/<option value="([^"]*)"/', $select[0], $values );
		preg_match( '/<option value="([^"]*)"[^>]*selected/', $select[0], $selected );
		return array( $values[1], $selected[1] ?? '', str_contains( $html, 'Install a language under Settings' ) );
	}

	public function test_language_field_without_languages_has_the_hint() {
		add_filter( 'get_available_languages', '__return_empty_array' );
		list( $values, $selected, $hint ) = $this->language_options();
		$this->assertSame( array( 'site-default' ), $values );
		$this->assertSame( 'site-default', $selected );
		$this->assertTrue( $hint );
		$this->assertStringContainsString( 'Install a language under Settings → General to choose one.', $this->render() );
	}

	public function test_language_field_lists_installed_languages() {
		add_filter( 'get_available_languages', fn() => array( 'de_DE', 'fr_FR' ) );
		list( $values, $selected, $hint ) = $this->language_options();
		$this->assertSame( array( 'site-default', 'de_DE', 'fr_FR' ), $values );
		$this->assertSame( 'site-default', $selected );
		$this->assertFalse( $hint );

		add_filter( 'locale', fn() => 'de_DE' );
		list( $values ) = $this->language_options();
		$this->assertSame( array( 'site-default', 'en_US', 'de_DE', 'fr_FR' ), $values );
	}

	public function test_twenty_languages_cost_no_extra_queries_and_little_time() {
		global $wpdb;
		wp_set_current_user( $this->admin()->ID );
		add_filter( 'get_available_languages', '__return_empty_array' );
		$this->render(); // Warm the caches, so the two counts compare like with like.
		$before = $wpdb->num_queries;
		$this->render_current();
		$none = $wpdb->num_queries - $before;

		$twenty = array();
		for ( $i = 10; $i < 30; $i++ ) {
			$twenty[] = 'xx_' . chr( 65 + $i % 26 ) . chr( 65 + $i % 7 );
		}
		add_filter( 'get_available_languages', fn() => $twenty );
		$before = $wpdb->num_queries;
		$this->render_current();
		$this->assertSame( $none, $wpdb->num_queries - $before );
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );

		$method = perftl_accessible( new \ReflectionMethod( AdminScreen::class, 'language_select' ) );
		$start  = hrtime( true );
		$method->invoke( null, $twenty );
		$this->assertLessThanOrEqual( 5.0, ( hrtime( true ) - $start ) / 1e6 );
	}

	public function test_locale_error_notice() {
		$_GET['perftl_error'] = 'locale';
		$this->assertStringContainsString( 'Choose a language from the Language list.', $this->render() );
		unset( $_GET['perftl_error'] );
	}

	public function test_script_only_on_our_screen() {
		AdminScreen::enqueue( 'users.php' );
		$this->assertFalse( wp_script_is( 'perftl-admin', 'enqueued' ) );
		AdminScreen::enqueue( 'users_page_performant-temporary-login' );
		$this->assertTrue( wp_script_is( 'perftl-admin', 'enqueued' ) );
	}

	/**
	 * A subscriber and an editor, who lack create_users or promote_users, get a 403 and no page.
	 */
	public function test_a_subscriber_and_an_editor_get_403_and_no_form_or_links() {
		$this->make();
		$die_handler = static function ( $message, $title = '', $args = array() ) {
			throw new \RuntimeException( 'die:' . ( $args['response'] ?? 500 ) . ':' . $message ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		$use_handler = static fn() => $die_handler;
		add_filter( 'wp_die_handler', $use_handler );

		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			ob_start();
			try {
				AdminScreen::render();
				$this->fail( "Expected a 403 for {$role}." );
			} catch ( \RuntimeException $e ) {
				$html = (string) ob_get_clean();
				$this->assertStringStartsWith( 'die:403:', $e->getMessage(), $role );
			}
			$this->assertSame( '', $html, "No markup for {$role}." );
		}
		remove_filter( 'wp_die_handler', $use_handler );
	}
}
