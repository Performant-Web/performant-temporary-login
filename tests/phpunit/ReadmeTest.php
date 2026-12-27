<?php
/**
 * The readme's refusal messages and developer hooks stay in step with the code.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Reads readme.txt and the source files as text; no WordPress needed.
 */
class ReadmeTest extends TestCase {

	/**
	 * Every message a person can see when a link or request is refused.
	 *
	 * @return array<int, array{0: string}>
	 */
	public static function refusal_messages(): array {
		return array(
			array( 'This link is not valid.' ),
			array( 'This link has expired.' ),
			array( 'This link was revoked.' ),
			array( 'This link was already used.' ),
			array( 'This link can no longer be used.' ),
			array( 'Too many attempts. Try again in a few minutes.' ),
			array( 'This page has expired. Open the link again.' ),
			array( 'Tick the box to confirm a link with the Administrator role.' ),
			array( 'The redirect must be a path on this site, such as /wp-admin/.' ),
			array( 'Choose a language from the Language list.' ),
		);
	}

	/**
	 * Reads a file from the plugin root.
	 *
	 * @param string $relative Path under the plugin root.
	 * @return string
	 */
	private function read( string $relative ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture, not a remote URL.
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );
	}

	/**
	 * The refusal text the readme must quote exactly.
	 *
	 * @dataProvider refusal_messages
	 * @param string $message The message as the code shows it.
	 */
	public function test_refusal_message_appears_verbatim_in_readme( string $message ): void {
		$this->assertStringContainsString( $message, $this->read( 'readme.txt' ) );
	}

	/**
	 * Keeps the list above honest: each message must still be in the code.
	 *
	 * @dataProvider refusal_messages
	 * @param string $message The message as the code shows it.
	 */
	public function test_refusal_message_is_still_in_the_source( string $message ): void {
		$source = $this->read( 'src/Login/LoginEndpoint.php' )
			. $this->read( 'src/Login/RateLimiter.php' )
			. $this->read( 'src/Links/LinkFactory.php' )
			. $this->read( 'src/Admin/AdminScreen.php' )
			. $this->read( 'src/Locale/LocaleChoice.php' );
		$this->assertStringContainsString( $message, $source );
	}

	/**
	 * The description no longer says the plugin is unreleased.
	 */
	public function test_readme_no_longer_says_in_development(): void {
		$this->assertStringNotContainsString( 'in development', $this->read( 'readme.txt' ) );
	}

	/**
	 * The developer section names the constant and every filter and action.
	 */
	public function test_readme_documents_developer_hooks_and_constant(): void {
		$readme = $this->read( 'readme.txt' );
		foreach ( array( 'PERFTL_MAX_EXPIRY_DAYS', 'perftl_allowed_roles', 'perftl_redirect_paths', 'perftl_remote_address', 'perftl_link_used' ) as $name ) {
			$this->assertStringContainsString( $name, $readme, $name );
		}
	}

	/**
	 * The outside-connections promise from SPEC §13 is stated to users.
	 */
	public function test_readme_states_no_outside_requests(): void {
		$this->assertStringContainsString( 'The plugin makes no outside requests.', $this->read( 'readme.txt' ) );
	}
}
