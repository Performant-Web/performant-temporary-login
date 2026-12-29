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

	/**
	 * The `Label: value` lines of the block, by label.
	 *
	 * @return array<string,string>
	 */
	private function counts(): array {
		preg_match_all( '/^((?:Links \w+)|Live links|Users left behind): (\S+)$/m', Diagnostics::text(), $m );
		return array_combine( $m[1], $m[2] );
	}

	public function test_counts_match_the_database() {
		global $wpdb;
		$ids    = $this->seed_report_links( time() );
		$counts = $this->counts();
		$table  = Schema::current_tables()['links'];
		$users  = $wpdb->users;

		$total = 0;
		foreach ( array( 'active', 'used', 'expired', 'revoked' ) as $state ) {
			$want   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s', $table, $state ) ); // phpcs:ignore WordPress.DB -- the test reads the table for its expected value.
			$total += $want;
			$this->assertSame( (string) $want, $counts[ "Links $state" ], "Links $state" );
		}
		$this->assertSame( count( $ids ), $total, 'the seed has one row per case' );

		$live = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state IN ( 'active', 'used' ) AND expires_at > %d", $table, time() ) ); // phpcs:ignore WordPress.DB -- the test reads the table for its expected value.
		$this->assertSame( (string) $live, $counts['Live links'] );

		// A link left behind: expired or revoked, its user still in the database (on multisite, still with a role here).
		$left = is_multisite()
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i l INNER JOIN %i m ON m.user_id = l.user_id AND m.meta_key = %s WHERE l.state IN ( 'expired', 'revoked' )", $table, $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities' ) ) // phpcs:ignore WordPress.DB -- the test reads the table for its expected value.
			: $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i l INNER JOIN %i u ON u.ID = l.user_id WHERE l.state IN ( 'expired', 'revoked' )", $table, $users ) ); // phpcs:ignore WordPress.DB -- the test reads the table for its expected value.
		$this->assertSame( (string) (int) $left, $counts['Users left behind'] );
		$this->assertSame( '1', $counts['Users left behind'], 'the seed leaves exactly one user behind' );
	}

	public function test_last_twenty_rows_match_the_database_with_ties() {
		global $wpdb;
		for ( $i = 1; $i <= 25; $i++ ) {
			// Four rows share each time, so only the id decides their order.
			$this->row( 1000000 + intdiv( $i, 4 ) * 60, $i );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT logged_at, link_id FROM %i ORDER BY logged_at DESC, id DESC LIMIT 20', Schema::current_tables()['log'] ) ); // phpcs:ignore WordPress.DB -- the test reads the table for its expected value.
		$want = array_map(
			static fn ( $row ): string => sprintf( '%s use link #%d', gmdate( 'Y-m-d H:i:s', (int) $row->logged_at ), (int) $row->link_id ),
			$rows
		);

		preg_match_all( '/^Row \d+: (.+)$/m', Diagnostics::text(), $m );
		$this->assertCount( 20, $want );
		$this->assertSame( $want, $m[1] );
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
		$before = $wpdb->num_queries;
		$html   = $this->capture();
		$links  = $wpdb->num_queries - $before;
		$this->assertStringNotContainsString( 'perftl-diagnostics', $html );
		$this->assertLessThanOrEqual( 12, $links );
		$_GET['tab'] = 'diagnostics';
		$this->assertStringContainsString( 'perftl-diagnostics', $this->capture() );
	}

	private function capture(): string {
		ob_start();
		AdminScreen::render();
		return (string) ob_get_clean();
	}
}
