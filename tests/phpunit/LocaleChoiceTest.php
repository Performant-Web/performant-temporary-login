<?php
/**
 * LocaleChoice and the language of a new link (SPEC §8 F8).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Links\Revoker;
use Performant\TemporaryLogin\Locale\LocaleChoice;

/**
 * Only installed languages are accepted.
 */
class LocaleChoiceTest extends LinkTestCase {

	/**
	 * Installed languages for the test.
	 *
	 * @var string[]
	 */
	private array $languages = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'get_available_languages', array( $this, 'languages' ) );
	}

	public function tear_down() {
		remove_filter( 'get_available_languages', array( $this, 'languages' ) );
		parent::tear_down();
	}

	public function languages(): array {
		return $this->languages;
	}

	private function create( string $locale, string $role = 'editor' ) {
		return ( new LinkFactory( $this->repo ) )->create( $this->admin(), new CreateRequest( 'Helper', $role, DAY_IN_SECONDS, 1, '', false, $locale ) );
	}

	public function test_installed_lists() {
		$this->assertSame( array(), LocaleChoice::installed() );
		$this->languages = array( 'de_DE', 'fr_FR' );
		$this->assertSame( array( 'de_DE', 'fr_FR' ), LocaleChoice::installed() );
		add_filter( 'locale', array( $this, 'german' ) );
		$this->assertSame( array( 'de_DE', 'fr_FR', 'en_US' ), LocaleChoice::installed() );
		remove_filter( 'locale', array( $this, 'german' ) );
	}

	public function german(): string {
		return 'de_DE';
	}

	public function test_resolve() {
		$this->languages = array( 'de_DE' );
		$this->assertSame( '', LocaleChoice::resolve( 'site-default' ) );
		$this->assertSame( 'de_DE', LocaleChoice::resolve( 'de_DE' ) );
		foreach ( array( '', ' ', 'es_ES', '../de_DE', 'de_DE ', 'DE_de' ) as $bad ) {
			$error = LocaleChoice::resolve( $bad );
			$this->assertWPError( $error, $bad );
			$this->assertSame( 'perftl_locale', $error->get_error_code() );
		}
	}

	public function test_factory_stores_locale() {
		$this->languages = array( 'de_DE' );
		$result          = $this->create( 'de_DE' );
		$this->assertSame( 'de_DE', get_user_meta( $result['user_id'], 'locale', true ) );
		$result = $this->create( 'site-default' );
		$this->assertSame( '', get_user_meta( $result['user_id'], 'locale', true ) );
	}

	public function test_uninstalled_locale_creates_nothing() {
		global $wpdb;
		$this->languages = array( 'de_DE' );
		$logs            = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::current_tables()['log'] ); // phpcs:ignore WordPress.DB
		$admin           = $this->admin();
		$users           = count_users()['total_users'];
		$error           = ( new LinkFactory( $this->repo ) )->create( $admin, new CreateRequest( 'Helper', 'editor', DAY_IN_SECONDS, 1, '', false, 'es_ES' ) );
		$this->assertWPError( $error );
		$this->assertSame( 'perftl_locale', $error->get_error_code() );
		$this->assertSame( $users, count_users()['total_users'] );
		$this->assertSame( 0, $this->repo->count() );
		$this->assertSame( $logs, $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::current_tables()['log'] ) ); // phpcs:ignore WordPress.DB
	}

	public function test_role_check_comes_first() {
		$this->languages = array( 'de_DE' );
		$editor          = new \WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$error           = ( new LinkFactory( $this->repo ) )->create( $editor, new CreateRequest( 'Helper', 'administrator', DAY_IN_SECONDS, 1, '', true, 'es_ES' ) );
		$this->assertContains( $error->get_error_code(), array( 'perftl_forbidden', 'perftl_role' ) );
		$ok = $this->create( 'de_DE', 'author' );
		$this->assertIsArray( $ok );
		$this->assertContains( 'author', ( new \WP_User( $ok['user_id'] ) )->roles );
	}

	public function test_revoke_removes_locale_meta() {
		global $wpdb;
		$this->languages = array( 'de_DE' );
		$result          = $this->create( 'de_DE' );
		$this->assertTrue( ( new Revoker( $this->repo, new UserRemover( $this->repo ) ) )->revoke( $result['link_id'] ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'locale'", $result['user_id'] ) ) ); // phpcs:ignore WordPress.DB
	}
}
