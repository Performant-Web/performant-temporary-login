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

	public function test_an_editor_is_refused_list_and_sees_no_rows() {
		$this->create_as_admin();
		$editor = new \WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->as_user( $editor );

		$rows = ( new Cli() )->list_rows();
		$this->assertWPError( $rows );
		$this->assertSame( 'perftl_forbidden', $rows->get_error_code() );
	}

	public function test_a_subscriber_is_refused_list() {
		$this->create_as_admin();
		$subscriber = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->as_user( $subscriber );

		$rows = ( new Cli() )->list_rows();
		$this->assertWPError( $rows );
		$this->assertSame( 'perftl_forbidden', $rows->get_error_code() );
	}

	public function test_list_without_a_user_is_refused() {
		$this->create_as_admin();
		wp_set_current_user( 0 );

		$rows = ( new Cli() )->list_rows();
		$this->assertWPError( $rows );
		$this->assertSame( 'perftl_cli_user', $rows->get_error_code() );
	}

	public function test_a_refused_list_leaves_the_links_unchanged() {
		$a      = $this->create_as_admin();
		$b      = $this->create_as_admin();
		$ids    = array( $a['link_id'], $b['link_id'] );
		$before = $this->link_rows( $ids );
		$live   = $this->repo->live_ids();

		$editor = new \WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->as_user( $editor );
		$this->assertWPError( ( new Cli() )->list_rows() );

		$this->assertSame( $before, $this->link_rows( $ids ) );
		$this->assertSame( $live, $this->repo->live_ids() );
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

	public function german_only(): array {
		return array( 'de_DE' );
	}

	public function test_an_installed_locale_becomes_the_users_locale() {
		add_filter( 'get_available_languages', array( $this, 'german_only' ) );
		$result = $this->create_as_admin( array( 'locale' => 'de_DE' ) );
		remove_filter( 'get_available_languages', array( $this, 'german_only' ) );

		$this->assertIsArray( $result );
		$user_id = $this->repo->find( $result['link_id'] )->user_id;
		$this->assertSame( 'de_DE', get_user_meta( $user_id, 'locale', true ) );
	}

	public function test_site_default_and_no_locale_store_no_locale() {
		foreach ( array( array(), array( 'locale' => 'site-default' ) ) as $over ) {
			$result = $this->create_as_admin( $over );
			$this->assertIsArray( $result );
			$user_id = $this->repo->find( $result['link_id'] )->user_id;
			$this->assertSame( '', get_user_meta( $user_id, 'locale', true ) );
		}
	}

	public function test_an_uninstalled_or_forged_locale_is_refused_and_creates_nothing() {
		add_filter( 'get_available_languages', array( $this, 'german_only' ) );
		$this->as_user( $this->admin() );
		$users_before = count_users()['total_users'];
		$errors       = array();
		foreach ( array( 'es_ES', '', true, '../de_DE' ) as $locale ) {
			$errors[] = ( new Cli() )->create_link( array_merge( $this->base(), array( 'locale' => $locale ) ) );
		}
		remove_filter( 'get_available_languages', array( $this, 'german_only' ) );

		foreach ( $errors as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'perftl_locale', $error->get_error_code() );
		}
		$this->assertSame( 0, $this->repo->count() );
		$this->assertSame( $users_before, count_users()['total_users'] );
	}

	public function test_the_create_docblock_lists_the_locale_option() {
		$doc = perftl_accessible( new \ReflectionMethod( Cli::class, 'create' ) )->getDocComment();
		$this->assertStringContainsString( '[--locale=<locale>]', $doc );
		$this->assertStringContainsString( ': A language installed on this site, such as de_DE, or site-default. Default site-default.', $doc );
	}

	/**
	 * The state and use count of each link, read back from the table, so a refusal that changed a row shows.
	 *
	 * @param int[] $ids Link ids.
	 * @return array<int,array{state:string,uses_made:int}>
	 */
	private function link_rows( array $ids ): array {
		$rows = array();
		foreach ( $ids as $id ) {
			$link        = $this->repo->find( $id );
			$rows[ $id ] = array(
				'state'     => $link->state,
				'uses_made' => $link->uses_made,
			);
		}
		return $rows;
	}

	public function test_an_editor_is_refused_revoke_by_id_and_all_and_nothing_changes() {
		$a      = $this->create_as_admin();
		$b      = $this->create_as_admin();
		$ids    = array( $a['link_id'], $b['link_id'] );
		$before = $this->link_rows( $ids );
		$live   = $this->repo->live_ids();

		$editor = new \WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->as_user( $editor );
		$cli = new Cli();

		$by_id = $cli->revoke_links( array( $a['link_id'] ), false );
		$this->assertWPError( $by_id );
		$this->assertSame( 'perftl_forbidden', $by_id->get_error_code() );

		$all = $cli->revoke_links( array(), true );
		$this->assertWPError( $all );
		$this->assertSame( 'perftl_forbidden', $all->get_error_code() );

		$this->assertSame( $before, $this->link_rows( $ids ) );
		$this->assertSame( $live, $this->repo->live_ids() );
		$this->assertNotFalse( get_userdata( $this->repo->find( $a['link_id'] )->user_id ) );
		$this->assertNotFalse( get_userdata( $this->repo->find( $b['link_id'] )->user_id ) );
	}
}
