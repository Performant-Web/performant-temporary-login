<?php
/**
 * The one-use update admits exactly one winner (SPEC §8 F2).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\Schema;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Reuses the table setup of LinkRepositoryTest.
 */
class RedeemRaceTest extends LinkTestCase {

	public function test_second_spend_fails_and_changes_nothing() {
		$id = $this->make();
		$this->assertTrue( $this->repo->spend( $id, 2000 ) );
		$after = $this->repo->find( $id );
		$this->assertSame( array( 'used', 1 ), array( $after->state, $after->uses_made ) );
		$this->assertFalse( $this->repo->spend( $id, 2000 ) );
		$this->assertEquals( $after, $this->repo->find( $id ) );
	}

	public function test_a_competing_connection_leaves_exactly_one_winner() {
		$id = $this->make();
		// The test case's open transaction would hold the row lock against the second connection.
		$GLOBALS['wpdb']->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
		$table = Schema::current_tables()['links'];
		$other = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions
		$host  = explode( ':', DB_HOST, 2 );
		$this->assertTrue( @$other->real_connect( $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) && ctype_digit( $host[1] ) ? (int) $host[1] : 3306 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$other->query( "UPDATE {$table} SET state = IF( uses_allowed <> 0 AND uses_made + 1 >= uses_allowed, 'used', state ), uses_made = uses_made + 1, last_used_at = 2000 WHERE id = {$id} AND state = 'active' AND expires_at > 2000 AND ( uses_allowed = 0 OR uses_made < uses_allowed )" );
		$theirs = $other->affected_rows;
		$other->close();

		$mine = $this->repo->spend( $id, 2000 );
		$this->assertSame( 1, $theirs + (int) $mine );
		$this->assertSame( 1, $this->repo->find( $id )->uses_made );
	}

	public function test_second_post_for_a_one_use_link_is_refused_as_used() {
		$creator = $this->admin();
		$result  = ( new \Performant\TemporaryLogin\Links\LinkFactory( $this->repo ) )->create( $creator, new \Performant\TemporaryLogin\Links\CreateRequest( 'Racer', 'editor' ) );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'wp_redirect', '__return_false' );
		$_SERVER['REMOTE_ADDR']    = '203.0.113.10';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			't'        => $query['t'],
			'_wpnonce' => wp_create_nonce( 'perftl_redeem_' . $result['link_id'] ),
		);
		$stop                      = static function (): void {
			throw new \RuntimeException( 'terminated' );
		};
		$bodies                    = array();
		foreach ( array( 1, 2 ) as $unused ) {
			ob_start();
			try {
				( new \Performant\TemporaryLogin\Login\LoginEndpoint( $this->repo, null, static function (): void {}, $stop ) )->handle();
			} catch ( \RuntimeException $e ) {
				unset( $e );
			}
			$bodies[] = (string) ob_get_clean();
		}
		$this->assertSame( '', $bodies[0] );
		$this->assertStringContainsString( 'This link was already used.', $bodies[1] );
		$this->assertSame( 1, $this->repo->find( $result['link_id'] )->uses_made );
		$_POST = array();
		delete_transient( 'perftl_rl_' . substr( hash( 'sha256', '203.0.113.10' ), 0, 32 ) );
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['REMOTE_ADDR'] );
		wp_set_current_user( 0 );
	}
}
