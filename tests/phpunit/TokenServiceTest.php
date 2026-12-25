<?php
/**
 * Unit tests for the token: making, formatting, parsing and comparing the secret.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Token\TokenService;
use PHPUnit\Framework\TestCase;

/**
 * Covers SPEC §8 F2 and §13: the secret, its hash, the strict parse and the constant-time compare.
 */
class TokenServiceTest extends TestCase {

	private const BASE64URL = '/^[A-Za-z0-9_-]{43}$/';

	public function test_new_secret_is_43_base64url_characters() {
		$this->assertMatchesRegularExpression( self::BASE64URL, TokenService::new_secret() );
	}

	public function test_new_secret_is_unique_across_1000_calls() {
		$secrets = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$secrets[ TokenService::new_secret() ] = true;
		}
		$this->assertCount( 1000, $secrets );
	}

	public function test_hash_is_sha256_in_64_lowercase_hex_characters() {
		$secret = 'known-input';
		$hash   = TokenService::hash( $secret );

		$this->assertSame( hash( 'sha256', $secret ), $hash );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
	}

	public function test_format_then_parse_gives_back_the_id_and_the_secret() {
		$secret = TokenService::new_secret();
		$parsed = TokenService::parse( TokenService::format( 12, $secret ) );

		$this->assertSame(
			array(
				'id'     => 12,
				'secret' => $secret,
			),
			$parsed
		);
	}

	public function test_format_joins_id_and_secret_with_a_dot() {
		$secret = TokenService::new_secret();

		$this->assertSame( '12.' . $secret, TokenService::format( 12, $secret ) );
	}

	/**
	 * Every malformed token is refused with null, so the caller gives the same generic refusal.
	 *
	 * @dataProvider malformed_tokens
	 * @param string $token The token to parse.
	 */
	public function test_parse_refuses_malformed_tokens( string $token ) {
		$this->assertNull( TokenService::parse( $token ) );
	}

	/**
	 * Malformed tokens, each of which must be refused.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function malformed_tokens(): array {
		$s = str_repeat( 'a', 43 );

		return array(
			'empty'                 => array( '' ),
			'id only'               => array( '12' ),
			'nothing after the dot' => array( '12.' ),
			'no id'                 => array( '.' . $s ),
			'id zero'               => array( '0.' . $s ),
			'negative id'           => array( '-1.' . $s ),
			'padding after secret'  => array( '12.' . $s . '=' ),
			'secret one short'      => array( '12.' . substr( $s, 1 ) ),
			'secret one long'       => array( '12.' . $s . 'x' ),
			'extra dot'             => array( '12.' . $s . '.x' ),
			'space in the id'       => array( '12 .' . $s ),
			'21-digit id'           => array( '111111111111111111111.' . $s ),
			'id too big for an int' => array( '99999999999999999999.' . $s ),
			'slash, not base64url'  => array( '12.' . substr( $s, 1 ) . '/' ),
			'trailing newline'      => array( '12.' . $s . "\n" ),
		);
	}

	public function test_matches_accepts_the_right_secret() {
		$secret = TokenService::new_secret();

		$this->assertTrue( TokenService::matches( $secret, TokenService::hash( $secret ) ) );
	}

	/**
	 * A secret that differs only at one position must be refused, wherever the difference is.
	 *
	 * @dataProvider differing_positions
	 * @param int $position Index of the character to change.
	 */
	public function test_matches_refuses_a_secret_differing_at_one_position( int $position ) {
		$secret               = TokenService::new_secret();
		$changed              = $secret;
		$changed[ $position ] = 'A' === $secret[ $position ] ? 'B' : 'A';

		$this->assertFalse( TokenService::matches( $changed, TokenService::hash( $secret ) ) );
	}

	/**
	 * Positions in the secret at which a one-character change must be refused.
	 *
	 * @return array<string, array{0: int}>
	 */
	public function differing_positions(): array {
		return array(
			'first character'  => array( 0 ),
			'middle character' => array( 21 ),
			'last character'   => array( 42 ),
		);
	}

	public function test_matches_refuses_every_secret_against_the_dummy_hash() {
		$this->assertSame( 64, strlen( TokenService::DUMMY_HASH ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', TokenService::DUMMY_HASH );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertFalse( TokenService::matches( TokenService::new_secret(), TokenService::DUMMY_HASH ) );
		}
		$this->assertFalse( TokenService::matches( '', TokenService::DUMMY_HASH ) );
	}
}
