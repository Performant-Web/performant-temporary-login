<?php
/**
 * WP-CLI commands (SPEC §8 F7), tested through the methods behind them.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cli\Cli;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * Create, list and revoke.
 */
class CliTest extends LinkTestCase {

	private function as_user( \WP_User $user ): void {
		wp_set_current_user( $user->ID );
	}

	private function base(): array {
		return array(
			'name' => 'Ann',
			'role' => 'editor',
		);
	}

	private function create_as_admin( array $over = array() ): array|\WP_Error {
		$this->as_user( $this->admin() );
		return ( new Cli() )->create_link( array_merge( $this->base(), $over ) );
	}

	public function test_create_returns_a_link_the_endpoint_accepts_and_stores_only_a_hash() {
		$result = $this->create_as_admin();
		$this->assertIsArray( $result );

		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'perftl', $query['action'] );
		$parsed = \Performant\TemporaryLogin\Token\TokenService::parse( $query['t'] );
		$this->assertNotNull( $parsed );

		$link = $this->repo->find( $result['link_id'] );
		$this->assertSame( 64, strlen( $link->token_hash ) );
		$this->assertStringNotContainsString( $parsed['secret'], $link->token_hash );
		$this->assertTrue( \Performant\TemporaryLogin\Token\TokenService::matches( $parsed['secret'], $link->token_hash ) );
		$this->assertSame( DAY_IN_SECONDS, $link->expires_at - $link->created_at );
		$this->assertSame( 1, $link->uses_allowed );
	}

	public function test_create_refusals_create_nothing() {
		$editor = new \WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->as_user( $editor );
		$error = ( new Cli() )->create_link( array_merge( $this->base(), array( 'role' => 'administrator' ), array( 'confirm-administrator' => '' ) ) );
		$this->assertWPError( $error );

		$this->assertWPError( $this->create_as_admin( array( 'role' => 'administrator' ) ), 'needs --confirm-administrator' );
		$this->assertWPError( $this->create_as_admin( array( 'expiry' => '0' ) ) );
		$this->assertWPError( $this->create_as_admin( array( 'expiry' => '337' ) ) );
		$this->assertWPError( $this->create_as_admin( array( 'uses' => 'twice' ) ) );

		wp_set_current_user( 0 );
		$none = ( new Cli() )->create_link( $this->base() );
		$this->assertWPError( $none );
		$this->assertSame( 'Run this with --user=<an administrator>.', $none->get_error_message() );

		$this->assertSame( 0, $this->repo->count() );
	}

	public function test_administrator_with_confirmation_and_until_expiry() {
		$result = $this->create_as_admin(
			array(
				'role'                  => 'administrator',
				'confirm-administrator' => '',
				'uses'                  => 'until-expiry',
				'expiry'                => '336',
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 0, $this->repo->find( $result['link_id'] )->uses_allowed );
	}

	public function test_list_is_newest_first_with_no_token_or_hash() {
		$first  = $this->create_as_admin();
		$second = $this->create_as_admin( array( 'name' => 'Bo' ) );

		$rows = ( new Cli() )->list_rows();
		$this->assertSame( array( $second['link_id'], $first['link_id'] ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 'id', 'name', 'role', 'state', 'creator', 'expires', 'uses', 'last_used' ), array_keys( $rows[0] ) );
		$this->assertSame( 'Bo', $rows[0]['name'] );
		$this->assertSame( '0 of 1', $rows[0]['uses'] );
		foreach ( $rows as $row ) {
			foreach ( $row as $value ) {
				$this->assertSame( 0, preg_match( '/[0-9a-f]{64}/i', (string) $value ) );
			}
		}
		$this->assertStringNotContainsString( 't=', wp_json_encode( $rows ) );
	}

	public function test_revoke_two_ids_all_and_unknown() {
		$a   = $this->create_as_admin();
		$b   = $this->create_as_admin();
		$c   = $this->create_as_admin();
		$d   = $this->create_as_admin();
		$cli = new Cli();

		$result = $cli->revoke_links( array( $a['link_id'], $b['link_id'] ), false );
		$this->assertSame( 2, $result['revoked'] );
		$this->assertSame( LinkRepository::STATE_REVOKED, $this->repo->find( $a['link_id'] )->state );
		$this->assertSame( LinkRepository::STATE_REVOKED, $this->repo->find( $b['link_id'] )->state );

		$result = $cli->revoke_links( array(), true );
		$this->assertSame( 2, $result['revoked'] );
		$this->assertSame( array(), $this->repo->live_ids() );
		$this->assertSame( LinkRepository::STATE_REVOKED, $this->repo->find( $d['link_id'] )->state );
		$this->assertNotNull( $c );

		$result = $cli->revoke_links( array( $a['link_id'] + 999 ), false );
		$this->assertSame( 0, $result['revoked'] );
		$this->assertArrayHasKey( $a['link_id'] + 999, $result['failed'] );
	}

	public function test_revoke_needs_ids_or_all_and_a_user() {
		$this->as_user( $this->admin() );
		$this->assertWPError( ( new Cli() )->revoke_links( array(), false ) );
		wp_set_current_user( 0 );
		$this->assertWPError( ( new Cli() )->revoke_links( array( 1 ), false ) );
	}
}
