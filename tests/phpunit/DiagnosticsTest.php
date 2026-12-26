<?php
/**
 * Copy diagnostics.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Admin\AdminScreen;
use Performant\TemporaryLogin\Admin\Diagnostics;
use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;

/**
 * The block has its sections, holds nothing personal and sends nothing.
 */
class DiagnosticsTest extends LinkTestCase {

	public function tear_down() {
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	private function row( int $at, int $link ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			Schema::current_tables()['log'],
			array(
				'logged_at'  => $at,
				'event'      => 'use',
				'link_id'    => $link,
				'creator_id' => 7,
				'address'    => '198.51.100.77',
			)
		);
	}

	public function test_text_has_each_section() {
		$text = Diagnostics::text();
		foreach ( array( 'Environment', 'Settings', 'Active plugins', 'Cron', 'Tables', 'Links', 'Last 20 log rows', 'Problems' ) as $heading ) {
			$this->assertStringContainsString( "== $heading ==", $text );
		}
	}

	public function test_last_twenty_rows_newest_first() {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->row( 1000000 + $i * 60, 100 + $i );
		}
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'link #125', $text );
		$this->assertStringContainsString( 'link #106', $text );
		$this->assertStringNotContainsString( 'link #105', $text );
		$this->assertLessThan( strpos( $text, 'link #124' ), strpos( $text, 'link #125' ) );
	}

	public function test_nothing_personal_or_secret() {
		$admin  = $this->admin();
		$result = ( new LinkFactory( $this->repo ) )->create( $admin, new CreateRequest( 'Zelda Helper', 'editor', DAY_IN_SECONDS, 1, '/wp-admin/' ) );
		$this->row( time(), (int) $result['link_id'] );
		$user = get_userdata( (int) $result['user_id'] );
		$link = $this->repo->find( (int) $result['link_id'] );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$text = Diagnostics::text() . print_r( Diagnostics::add_to_site_health( array() ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		foreach ( array( $result['url'], (string) end( $query ), $link->token_hash, $user->user_login, $user->display_name, $admin->user_email, '198.51.100.77', '/wp-admin/' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		$this->assertDoesNotMatchRegularExpression( '/[0-9a-f]{64}/', $text );
	}

	public function test_unscheduled_cleanup_is_a_problem() {
		wp_clear_scheduled_hook( Lifecycle::CRON_HOOK );
		$this->assertStringContainsString( 'The hourly cleanup is not scheduled. Deactivate and activate the plugin.', Diagnostics::text() );
	}

	public function test_site_health_section_and_no_http() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'blocked' );
			}
		);
		Diagnostics::register();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
		Diagnostics::text();
		$this->assertArrayHasKey( 'performant-temporary-login', $info );
		$this->assertNotEmpty( $info['performant-temporary-login']['fields'] );
		$this->assertSame( 0, $calls );
	}

	public function test_links_tab_does_not_build_the_block() {
		wp_set_current_user( $this->admin()->ID );
		global $wpdb;
		$run   = static function (): int {
			global $wpdb;
			$before = $wpdb->num_queries;
			ob_start();
			AdminScreen::render();
			ob_end_clean();
			return $wpdb->num_queries - $before;
		};
		$links = $run();
		$this->assertStringNotContainsString( 'perftl-diagnostics', (string) $this->capture() );
		$_GET['tab'] = 'diagnostics';
		$this->assertStringContainsString( 'perftl-diagnostics', (string) $this->capture() );
		$this->assertLessThanOrEqual( 12, $links );
	}

	private function capture(): string {
		ob_start();
		AdminScreen::render();
		return (string) ob_get_clean();
	}
}
