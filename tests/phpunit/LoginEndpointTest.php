<?php
/**
 * LoginEndpoint: confirm page, redeem, refusals and the 429 (SPEC §8 F2, §12).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Login\LoginEndpoint;
use Performant\TemporaryLogin\Login\RateLimiter;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * Drives the handler with prepared superglobals.
 */
class LoginEndpointTest extends LinkTestCase {

	/**
	 * Headers the handler sent.
	 *
	 * @var string[]
	 */
	private array $headers = array();

	/**
	 * Redirect locations seen.
	 *
	 * @var string[]
	 */
	private array $redirects = array();

	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		// LinkTestCase's DDL commits, so counters from an earlier test are still stored.
		delete_transient( 'perftl_rl_' . substr( hash( 'sha256', '203.0.113.9' ), 0, 32 ) );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirects[] = $location;
				return false;
			}
		);
		$this->headers   = array();
		$this->redirects = array();
	}

	public function tear_down() {
		delete_transient( 'perftl_rl_' . substr( hash( 'sha256', '203.0.113.9' ), 0, 32 ) );
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['REQUEST_METHOD'], $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Make a link.
	 *
	 * @param array         $request name, role, uses, path, confirm.
	 * @param \WP_User|null $creator Creator; a new administrator when null.
	 * @return array Row id, user id, token, creator.
	 */
	private function link( array $request = array(), ?\WP_User $creator = null ): array {
		$creator = $creator ?? $this->admin();
		$args    = array_merge(
			array(
				'name' => 'Helper',
				'role' => 'editor',
			),
			$request
		);
		$result  = ( new LinkFactory( $this->repo ) )->create( $creator, new CreateRequest( $args['name'], $args['role'], DAY_IN_SECONDS, $args['uses'] ?? 1, $args['path'] ?? '', $args['confirm'] ?? false ) );
		$this->assertIsArray( $result );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		return array( $result['link_id'], $result['user_id'], $query['t'], $creator );
	}

	/**
	 * Run the handler.
	 *
	 * @param string   $method  GET or POST.
	 * @param string   $token   The t value.
	 * @param int|null $link_id Link id for the nonce.
	 * @return array Status, body.
	 */
	private function run_request( string $method, string $token, ?int $link_id = null ): array {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = array();
		$_POST                     = array();
		if ( 'POST' === $method ) {
			$_POST['t']        = $token;
			$_POST['_wpnonce'] = null === $link_id ? '' : wp_create_nonce( 'perftl_redeem_' . $link_id );
		} else {
			$_GET['t'] = $token;
		}
		$status = 0;
		add_filter(
			'status_header',
			function ( $header, $code ) use ( &$status ) {
				$status = $code;
				return $header;
			},
			10,
			2
		);
		$this->headers = array();
		$endpoint      = new LoginEndpoint(
			$this->repo,
			null,
			function ( string $line ): void {
				$this->headers[] = $line;
			},
			static function (): void {
				throw new \RuntimeException( 'terminated' );
			}
		);
		ob_start();
		try {
			$endpoint->handle();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$body = (string) ob_get_clean();
		return array( $status, $body );
	}

	private function reject( string $token ): array {
		return $this->run_request( 'GET', $token );
	}

	public function test_get_shows_confirm_page_and_spends_nothing() {
		list( $id, , $token )  = $this->link();
		list( $status, $body ) = $this->run_request( 'GET', $token );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( 'Sign in as Helper', $body );
		$this->assertStringContainsString( 'Role: Editor', $body );
		$this->assertStringContainsString( 'skips any second sign-in step', $body );
		$this->assertContains( 'Cache-Control: no-store, private', $this->headers );
		$this->assertContains( 'Referrer-Policy: no-referrer', $this->headers );
		$this->assertContains( 'X-Robots-Tag: noindex', $this->headers );
		$row = $this->repo->find( $id );
		$this->assertSame( array( 0, 0 ), array( $row->uses_made, $row->last_used_at ) );
	}

	public function test_post_spends_one_use_and_signs_in() {
		list( $id, $user_id, $token ) = $this->link();
		$fired                        = array();
		add_action(
			'perftl_link_used',
			function ( $link_id ) use ( &$fired ) {
				$fired[] = $link_id;
			}
		);
		$this->run_request( 'POST', $token, $id );
		$this->assertSame( 1, $this->repo->find( $id )->uses_made );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assertSame( array( $id ), $fired );
		$this->assertCount( 1, $this->redirects );
		$this->assertStringNotContainsString( 't=', $this->redirects[0] );
		$this->assertSame( admin_url(), $this->redirects[0] );
	}

	public function test_redirect_path_is_used() {
		list( $id, , $token ) = $this->link( array( 'path' => '/wp-admin/edit.php' ) );
		$this->run_request( 'POST', $token, $id );
		$this->assertSame( home_url( '/wp-admin/edit.php' ), $this->redirects[0] );
	}

	public function test_used_link_is_refused() {
		list( $id, , $token ) = $this->link();
		$this->run_request( 'POST', $token, $id );
		wp_set_current_user( 0 );
		list( $status, $body ) = $this->run_request( 'GET', $token );
		$this->assertSame( 403, $status );
		$this->assertStringContainsString( 'This link was already used.', $body );
	}

	public function test_bad_tokens_are_refused_identically() {
		list( $id, , $token ) = $this->link();
		$secret               = explode( '.', $token )[1];
		$wrong                = $id . '.' . strrev( $secret );
		$unknown              = ( $id + 999 ) . '.' . $secret;
		$results              = array( $this->reject( $wrong ), $this->reject( $unknown ), $this->reject( 'junk' ), $this->reject( '' ) );
		foreach ( $results as $result ) {
			$this->assertSame( 403, $result[0] );
			$this->assertStringContainsString( 'This link is not valid.', $result[1] );
			$this->assertSame( $results[0], $result );
			$this->assertStringNotContainsString( $secret, $result[1] );
		}
	}

	public function test_revoked_and_expired_have_their_own_messages() {
		list( $id, , $token ) = $this->link();
		$this->repo->set_state( $id, LinkRepository::STATE_REVOKED );
		$this->assertStringContainsString( 'This link was revoked.', $this->reject( $token )[1] );
		$this->repo->set_state( $id, LinkRepository::STATE_ACTIVE );
		global $wpdb;
		$wpdb->update( \Performant\TemporaryLogin\Lifecycle\Schema::current_tables()['links'], array( 'expires_at' => time() - 5 ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		$this->assertStringContainsString( 'This link has expired.', $this->reject( $token )[1] );
	}

	public function test_deleted_creator_is_refused() {
		list( , , $token, $creator ) = $this->link();
		wp_delete_user( $creator->ID );
		$this->assertStringContainsString( 'can no longer be used', $this->reject( $token )[1] );
	}

	public function test_demoted_creator_is_refused() {
		$options                     = array(
			'role'    => 'administrator',
			'confirm' => true,
		);
		list( , , $token, $creator ) = $this->link( $options, $this->admin() );
		( new \WP_User( $creator->ID ) )->set_role( 'editor' );
		if ( is_multisite() ) {
			revoke_super_admin( $creator->ID );
		}
		$this->assertStringContainsString( 'can no longer be used', $this->reject( $token )[1] );
	}

	public function test_missing_nonce_is_refused_and_spends_nothing() {
		list( $id, , $token )  = $this->link();
		list( $status, $body ) = $this->run_request( 'POST', $token, null );
		$this->assertSame( 403, $status );
		$this->assertStringContainsString( 'This page has expired.', $body );
		$this->assertSame( 0, $this->repo->find( $id )->uses_made );
	}

	public function test_eleventh_request_after_ten_refusals_is_429() {
		for ( $i = 0; $i < RateLimiter::LIMIT; $i++ ) {
			$this->assertSame( 403, $this->reject( 'junk' )[0], 'request ' . ( $i + 1 ) );
		}
		list( $status ) = $this->reject( 'junk' );
		$this->assertSame( 429, $status );
		$this->assertNotEmpty( preg_grep( '/^Retry-After: \d+$/', $this->headers ) );
	}

	public function test_post_runs_at_most_twelve_queries() {
		global $wpdb;
		list( $id, , $token ) = $this->link();
		$before               = $wpdb->num_queries;
		$this->run_request( 'POST', $token, $id );
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $before );
	}

	/**
	 * Log rows, oldest first.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function log_rows(): array {
		global $wpdb;
		$table = \Performant\TemporaryLogin\Lifecycle\Schema::current_tables()['log'];
		return $wpdb->get_results( "SELECT * FROM {$table} WHERE event <> 'create' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function test_sign_in_logs_one_use_row() {
		list( $id, , $token, $creator ) = $this->link();
		$this->run_request( 'POST', $token, $id );
		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'use', $rows[0]['event'] );
		$this->assertSame( (string) $id, $rows[0]['link_id'] );
		$this->assertSame( (string) $creator->ID, $rows[0]['creator_id'] );
		$this->assertSame( '203.0.113.9', $rows[0]['address'] );
	}

	public function test_wrong_secret_logs_a_refuse_row_with_the_link() {
		list( $id, , $token, $creator ) = $this->link();
		$this->reject( $id . '.' . str_repeat( 'a', 43 ) );
		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'refuse', $rows[0]['event'] );
		$this->assertSame( (string) $id, $rows[0]['link_id'] );
		$this->assertSame( (string) $creator->ID, $rows[0]['creator_id'] );
		$this->assertSame( '203.0.113.9', $rows[0]['address'] );
	}

	public function test_unknown_link_logs_refuse_with_zero_ids() {
		$this->reject( 'junk' );
		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'refuse', '0', '0' ), array( $rows[0]['event'], $rows[0]['link_id'], $rows[0]['creator_id'] ) );
	}

	public function test_used_link_logs_a_refuse_row() {
		list( $id, , $token ) = $this->link();
		$this->run_request( 'POST', $token, $id );
		$this->reject( $token );
		$this->assertSame( array( 'use', 'refuse' ), array_column( $this->log_rows(), 'event' ) );
	}

	/**
	 * Sign a user in on this request with a real session token and auth cookie.
	 *
	 * @param \WP_User $user The user.
	 * @return string The session token.
	 */
	private function sign_in_as( \WP_User $user ): string {
		$expiration                   = time() + DAY_IN_SECONDS;
		$token                        = \WP_Session_Tokens::get_instance( $user->ID )->create( $expiration );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, $expiration, 'logged_in', $token );
		wp_set_current_user( $user->ID );
		return $token;
	}

	public function test_confirm_page_says_a_signed_in_user_will_be_signed_out() {
		list( , , $token )    = $this->link();
		$administrator        = $this->admin();
		$this->sign_in_as( $administrator );
		list( $status, $body ) = $this->run_request( 'GET', $token );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString(
			'You are signed in as ' . esc_html( $administrator->display_name ) . '. Continuing signs you out of that account first.',
			$body
		);
	}

	public function test_post_ends_the_other_session_and_signs_in_the_temporary_user() {
		list( $id, $user_id, $token ) = $this->link();
		$administrator                = $this->admin();
		$other_token                  = $this->sign_in_as( $administrator );
		$this->run_request( 'POST', $token, $id );
		$this->assertEmpty( \WP_Session_Tokens::get_instance( $administrator->ID )->get( $other_token ) );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assertSame( 1, $this->repo->find( $id )->uses_made );
	}

	public function test_confirm_page_has_no_signed_out_notice_when_nobody_is_signed_in() {
		list( , , $token )     = $this->link();
		list( , $body )        = $this->run_request( 'GET', $token );
		$this->assertStringNotContainsString( 'Continuing signs you out', $body );
	}

	public function test_a_429_logs_nothing() {
		for ( $i = 0; $i < RateLimiter::LIMIT; $i++ ) {
			$this->reject( 'junk' );
		}
		$before = count( $this->log_rows() );
		$this->assertSame( 429, $this->reject( 'junk' )[0] );
		$this->assertCount( $before, $this->log_rows() );
	}
}
