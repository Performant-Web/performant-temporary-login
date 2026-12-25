<?php
/**
 * Lifecycle: tables, verified install, hourly event, network refusal.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\LinkRepository;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Lifecycle and Schema. DDL commits in MySQL, so the tables are real and dropped by hand.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The test case turns CREATE TABLE into temporary tables, which SHOW TABLES can't see.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		$this->drop_all();
		wp_clear_scheduled_hook( Lifecycle::CRON_HOOK );
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Schema::current_tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		}
		delete_option( Lifecycle::OPTION );
		wp_clear_scheduled_hook( Lifecycle::CRON_HOOK );
	}

	private function keys( string $table ): array {
		global $wpdb;
		return array_values( array_unique( $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_activation_creates_tables_keys_and_version() {
		global $wpdb;
		Lifecycle::activate( false );
		$tables = Schema::current_tables();

		$this->assertEqualsCanonicalizing( array( 'PRIMARY', 'user_id', 'state_expires' ), $this->keys( $tables['links'] ) );
		$this->assertEqualsCanonicalizing( array( 'PRIMARY', 'logged_at', 'link_id' ), $this->keys( $tables['log'] ) );
		$this->assertSame( '1', get_option( 'perftl_db_version' ) );
		$this->assertTrue( Lifecycle::tables_ok() );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perftl_db_version' ) ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_activating_twice_changes_nothing_and_schedules_once() {
		Lifecycle::activate( false );
		$first = wp_next_scheduled( Lifecycle::CRON_HOOK );
		Lifecycle::activate( false );
		$this->assertSame( $first, wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertSame( '1', get_option( 'perftl_db_version' ) );
		$this->assertCount( 1, array_filter( (array) _get_cron_array(), static fn( $hooks ) => isset( $hooks[ Lifecycle::CRON_HOOK ] ) ) );
	}

	public function test_a_failed_table_creation_does_not_throw_or_write_the_version() {
		$links = Schema::current_tables()['links'];
		add_filter(
			'query',
			static function ( $sql ) use ( $links ) {
				return ( 0 === stripos( ltrim( $sql ), 'CREATE TABLE ' . $links ) ) ? 'CREATE TABLE broken (' : $sql;
			}
		);
		$wpdb_suppress = $GLOBALS['wpdb']->suppress_errors( true );
		Lifecycle::activate( false );
		$GLOBALS['wpdb']->suppress_errors( $wpdb_suppress );

		$this->assertFalse( get_option( 'perftl_db_version' ) );
		$this->assertFalse( Lifecycle::tables_ok() );
	}

	public function test_deactivation_clears_the_event_and_keeps_data() {
		Lifecycle::activate( false );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertTrue( Lifecycle::tables_ok() );
		global $wpdb;
		foreach ( Schema::current_tables() as $table ) {
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * A temporary user with a marked link that expires at the given time.
	 *
	 * @param int  $expires_at Unix time the link expires.
	 * @param bool $signed_in  Whether the user has a session open.
	 * @return array{0:int,1:int,2:string} Link id, user id, session token ('' when not signed in).
	 */
	private function temp_user_with_link( int $expires_at, bool $signed_in = false ): array {
		$repo    = new LinkRepository();
		$creator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link    = $repo->insert(
			array(
				'user_id'       => $user,
				'creator_id'    => $creator,
				'role'          => 'editor',
				'token_hash'    => str_repeat( 'a', 64 ),
				'created_at'    => time() - 60,
				'expires_at'    => $expires_at,
				'uses_allowed'  => 1,
				'redirect_path' => '/wp-admin/',
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		$token = $signed_in ? \WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS ) : '';
		return array( $link, $user, $token );
	}

	public function test_deactivation_revokes_live_links_and_removes_their_users_and_keeps_rows() {
		Lifecycle::activate( false );
		$repo                               = new LinkRepository();
		list( $first, $first_user, $token ) = $this->temp_user_with_link( time() + HOUR_IN_SECONDS, true );
		list( $second, $second_user )       = $this->temp_user_with_link( time() + HOUR_IN_SECONDS );
		list( $expired, $expired_user )     = $this->temp_user_with_link( time() - 10 );

		Lifecycle::deactivate();

		$this->assertSame( LinkRepository::STATE_REVOKED, $repo->find( $first )->state );
		$this->assertSame( LinkRepository::STATE_REVOKED, $repo->find( $second )->state );
		$this->assertSame( LinkRepository::STATE_ACTIVE, $repo->find( $expired )->state );
		$this->assertFalse( get_userdata( $first_user ) );
		$this->assertFalse( get_userdata( $second_user ) );
		$this->assertNotFalse( get_userdata( $expired_user ) );
		$this->assertFalse( \WP_Session_Tokens::get_instance( $first_user )->verify( $token ) );
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertTrue( Lifecycle::tables_ok() );
		$this->assertSame( 3, $repo->count() );
	}

	public function test_deactivation_without_tables_is_silent_and_clears_the_event() {
		Lifecycle::activate( false );
		$this->drop_all();
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Lifecycle::CRON_HOOK );

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
	}

	public function test_network_activation_is_refused_and_creates_nothing() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$handler = static function ( $message ) {
			throw new WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter(
			'wp_die_handler',
			static function () use ( $handler ) {
				return $handler;
			}
		);
		try {
			Lifecycle::activate( true );
			$this->fail( 'Expected WPDieException.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'Activate it on each site', $e->getMessage() );
		}
		foreach ( Schema::current_tables() as $table ) {
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB
		}
	}

	public function test_deleted_sites_drop_both_tables() {
		$tables = apply_filters( 'wpmu_drop_tables', array( 'x' ), 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		foreach ( Schema::current_tables() as $table ) {
			$this->assertContains( $table, $tables );
		}
	}
}
