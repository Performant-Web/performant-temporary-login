<?php
/**
 * The Log tab.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Admin\AdminScreen;
use Performant\TemporaryLogin\Lifecycle\Schema;

/**
 * Renders the Log tab and inspects the HTML.
 */
class LogTabTest extends LinkTestCase {

	public function tear_down() {
		unset( $_GET['tab'], $_GET['paged'] );
		parent::tear_down();
	}

	private function render(): string {
		$_GET['tab'] = 'log';
		wp_set_current_user( $this->admin()->ID );
		ob_start();
		AdminScreen::render();
		return (string) ob_get_clean();
	}

	private function row( int $at, string $event = 'use', int $link = 0, int $creator = 0, string $address = '' ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			Schema::current_tables()['log'],
			array(
				'logged_at'  => $at,
				'event'      => $event,
				'link_id'    => $link,
				'creator_id' => $creator,
				'address'    => $address,
			)
		);
	}


	public function test_paging_newest_first_by_time_then_id() {
		global $wpdb;
		// Rows 1-60: id 60 shares its time with id 59, so id breaks the tie; times otherwise rise with id.
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->row( 100000 + min( $i, 59 ) * 60, 'use', 0, 0, sprintf( '10.0.0.%d', $i ) );
		}
		$html = $this->render();
		$this->assertSame( 50, substr_count( $html, 'data-colname="Time"' ) );
		$this->assertLessThan( strpos( $html, '10.0.0.59<' ), strpos( $html, '10.0.0.60<' ), 'id 60 before id 59' );
		$this->assertNotFalse( strpos( $html, '10.0.0.11<' ), 'the 50th newest is id 11' );
		$this->assertFalse( strpos( $html, '10.0.0.10<' ) );
		$this->assertGreaterThan( strpos( $html, '10.0.0.12<' ), strpos( $html, '10.0.0.11<' ) );

		$_GET['paged'] = 2;
		$html          = $this->render();
		$this->assertSame( 10, substr_count( $html, 'data-colname="Time"' ) );
		$this->assertNotFalse( strpos( $html, '10.0.0.10<' ) );
		$this->assertNotFalse( strpos( $html, '10.0.0.1<' ) );
		$this->assertFalse( strpos( $html, '10.0.0.11<' ) );
	}

	public function test_event_words_names_and_placeholders() {
		$user    = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Temp Tina',
			)
		);
		$creator = $this->admin()->ID;
		$link    = $this->marked_link( $user, $creator );
		$words   = array(
			'create'        => 'Link created',
			'use'           => 'Signed in',
			'refuse'        => 'Refused',
			'revoke'        => 'Revoked',
			'expire'        => 'Expired',
			'remove'        => 'User removed',
			'remove_failed' => 'User not removed',
		);
		$t       = 1000;
		foreach ( array_keys( $words ) as $event ) {
			$this->row( ++$t, $event, $link, $creator, '' );
		}
		$this->row( ++$t, 'refuse', 0, 0, '' );
		$html = $this->render();
		foreach ( $words as $word ) {
			$this->assertStringContainsString( '>' . $word . '<', $html );
		}
		$this->assertStringContainsString( '#' . $link . ' Temp Tina', $html );
		$this->assertStringContainsString( '—', $html );

		wp_delete_user( $user );
		$html = $this->render();
		$this->assertStringContainsString( '>#' . $link . '<', $html );
		$this->assertStringNotContainsString( 'Temp Tina', $html );
	}

	public function test_empty_state_and_no_token() {
		$html = $this->render();
		$this->assertStringContainsString( 'Nothing logged yet.', $html );
		$this->assertStringNotContainsString( str_repeat( 'a', 64 ), $html );
		$this->assertStringNotContainsString( 'action=perftl', $html );
		$this->assertStringNotContainsString( 'name="admin_confirm"', $html, 'the create form shows on Links only' );
	}

	public function test_tables_missing_shows_the_error() {
		wp_set_current_user( $this->admin()->ID );
		$this->drop_tables();
		add_filter( 'query', fn( $q ) => str_contains( $q, 'CREATE TABLE' ) ? 'SELECT 1' : $q );
		$_GET['tab'] = 'log';
		ob_start();
		AdminScreen::on_load();
		AdminScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'tables could not be created', $html );
	}

	public function test_five_thousand_rows_and_a_thousand_links_cost_at_most_twelve_queries() {
		global $wpdb;
		$log = Schema::current_tables()['log'];
		for ( $i = 1; $i <= 1000; $i++ ) {
			$this->make( array( 'user_id' => 900000 + $i ) );
		}
		$values = array();
		for ( $i = 1; $i <= 5000; $i++ ) {
			$values[] = '(' . ( 2000 + $i ) . ",'use'," . ( 1 + $i % 1000 ) . ',1,\'\')';
		}
		$wpdb->query( "INSERT INTO {$log} (logged_at, event, link_id, creator_id, address) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
		wp_set_current_user( $this->admin()->ID );
		$_GET['tab'] = 'log';
		$before      = $wpdb->num_queries;
		ob_start();
		AdminScreen::render();
		ob_end_clean();
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
	}
}
