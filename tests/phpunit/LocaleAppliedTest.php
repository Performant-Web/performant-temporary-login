<?php
/**
 * Where WordPress core shows a link user's language (SPEC §15.6, §15.7, §8 F8).
 *
 * Nothing of ours changes core's choice: these tests record what core does, and the readme
 * FAQ says only what they show. Core source read for this (WordPress 6.8): determine_locale()
 * uses get_user_locale() only when is_admin(), or for `_locale=user` on a JSON request; the
 * toolbar code (admin-bar.php, class-wp-admin-bar.php) never switches locale.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Login\LoginEndpoint;
use Performant\TemporaryLogin\Login\RateLimiter;

require_once __DIR__ . '/LinkTestCase.php';

/**
 * A link user with de_DE, signed in, in each kind of request.
 */
class LocaleAppliedTest extends LinkTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'get_available_languages', array( $this, 'languages' ) );
	}

	public function tear_down() {
		remove_filter( 'get_available_languages', array( $this, 'languages' ) );
		unset( $GLOBALS['current_screen'], $GLOBALS['show_admin_bar'], $GLOBALS['wp_admin_bar'] );
		unset( $_GET['_locale'], $_GET['t'], $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD'], $_SERVER['REMOTE_ADDR'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Installed languages, as core's filter sees them.
	 *
	 * @return string[]
	 */
	public function languages(): array {
		return array( 'de_DE' );
	}

	/**
	 * A link whose user has de_DE.
	 *
	 * @return array{0: int, 1: string} User id, token.
	 */
	private function german_link(): array {
		$result = ( new LinkFactory( $this->repo ) )->create( $this->admin(), new CreateRequest( 'Helper', 'editor', DAY_IN_SECONDS, 1, '', false, 'de_DE' ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'de_DE', get_user_meta( $result['user_id'], 'locale', true ) );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		return array( $result['user_id'], $query['t'] );
	}

	/** The link user, signed in as core does after the redeem. */
	private function sign_in_link_user(): void {
		list( $user_id ) = $this->german_link();
		wp_set_current_user( $user_id );
	}

	public function test_admin_screens_use_the_links_language() {
		$this->sign_in_link_user();
		set_current_screen( 'dashboard' );
		$this->assertTrue( is_admin() );
		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_front_end_stays_in_the_sites_language() {
		$this->sign_in_link_user();
		$this->assertFalse( is_admin() );
		$this->assertSame( get_locale(), determine_locale() );
		$this->assertSame( 'en_US', determine_locale() );
	}

	public function test_rest_with_locale_user_uses_the_links_language() {
		$this->sign_in_link_user();
		$_GET['_locale']        = 'user';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_front_end_toolbar_stays_in_the_sites_language() {
		$this->sign_in_link_user();
		show_admin_bar( true );
		$this->assertTrue( is_admin_bar_showing() );
		_wp_admin_bar_init();

		$seen = array();
		$spy  = static function () use ( &$seen ): void {
			$seen[] = determine_locale();
		};
		add_action( 'admin_bar_menu', $spy, PHP_INT_MAX );
		ob_start();
		wp_admin_bar_render();
		ob_end_clean();
		remove_action( 'admin_bar_menu', $spy, PHP_INT_MAX );

		$this->assertSame( array( 'en_US' ), $seen );
	}

	public function test_confirm_page_stays_in_the_sites_language() {
		list( , $token )           = $this->german_link();
		$pagenow                   = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow']        = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the endpoint runs on wp-login.php; restored below.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REMOTE_ADDR']    = '203.0.113.10';
		$_GET['t']                 = $token;
		delete_transient( 'perftl_rl_' . substr( hash( 'sha256', '203.0.113.10' ), 0, 32 ) );

		// Our own strings are translated while the page is built: note the request's locale each time.
		$seen = array();
		$spy  = static function ( $translation ) use ( &$seen ) {
			$seen[ determine_locale() ] = true;
			return $translation;
		};
		add_filter( 'gettext_performant-temporary-login', $spy );
		$endpoint = new LoginEndpoint(
			$this->repo,
			new RateLimiter(),
			static function (): void {},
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
		remove_filter( 'gettext_performant-temporary-login', $spy );
		$GLOBALS['pagenow'] = $pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the value saved above.

		$this->assertStringContainsString( 'name="t"', $body, 'The confirm page was shown.' );
		$this->assertSame( array( 'en_US' ), array_keys( $seen ) );
	}
}
