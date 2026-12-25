<?php
/**
 * The secret is stored nowhere and appears in no error or mail (SPEC §6.3).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Token\TokenService;

/**
 * Later issues extend this with the screen HTML (#11) and the log (milestone 4).
 */
class NoTokenLeakTest extends LinkTestCase {

	public function test_secret_is_in_no_table_mail_or_error() {
		global $wpdb;
		$admin   = $this->admin();
		$factory = new LinkFactory( $this->repo );
		reset_phpmailer_instance();

		$result = $factory->create( $admin, new CreateRequest( 'Helper', 'editor', DAY_IN_SECONDS, 1, '/wp-admin/' ) );
		$this->assertIsArray( $result );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$secret = TokenService::parse( $query['t'] )['secret'];

		$tables = array( $wpdb->options, $wpdb->usermeta, Schema::current_tables()['links'], Schema::current_tables()['log'] );
		foreach ( $tables as $table ) {
			$dump = wp_json_encode( $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ) ); // phpcs:ignore WordPress.DB
			$this->assertStringNotContainsString( $secret, (string) $dump, $table );
		}
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );

		$bad = array(
			new CreateRequest( '', 'editor' ),
			new CreateRequest( 'x', 'administrator' ),
			new CreateRequest( 'x', 'editor', 5 ),
			new CreateRequest( 'x', 'editor', DAY_IN_SECONDS, 1, '//evil.test' ),
		);
		foreach ( $bad as $request ) {
			$error = $factory->create( $admin, $request );
			$this->assertWPError( $error );
			$this->assertStringNotContainsString( $secret, $error->get_error_message() );
			$this->assertStringNotContainsString( 't=', $error->get_error_message() );
		}
	}

	public function test_screen_html_after_a_create_holds_no_secret() {
		$admin  = $this->admin();
		$result = ( new LinkFactory( $this->repo ) )->create( $admin, new CreateRequest( 'Helper', 'editor' ) );
		parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		$secret = TokenService::parse( $query['t'] )['secret'];
		wp_set_current_user( $admin->ID );
		ob_start();
		\Performant\TemporaryLogin\Admin\AdminScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( $secret, $html );
		$this->assertStringNotContainsString( 'action=perftl', $html );
	}
}
