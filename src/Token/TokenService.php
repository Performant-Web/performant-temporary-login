<?php
/**
 * Makes, formats, parses and checks the sign-in token: `<link id>.<secret>` (SPEC §9 "Token", §13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Token;

/**
 * Holds no state: no database, no hooks. The caller stores only the hash this returns.
 */
final class TokenService {

	/**
	 * Compared when a link id is unknown, so an unknown id costs the same work as a wrong secret (SPEC §8 F2).
	 */
	public const DUMMY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

	/**
	 * `\z`, not `$`: a plain `$` also matches before a trailing newline.
	 */
	private const PATTERN = '/^([1-9][0-9]{0,19})\.([A-Za-z0-9_-]{43})\z/';

	/**
	 * Make a new secret: 256 bits from the system CSPRNG, base64url without padding.
	 *
	 * @return string 43 characters.
	 */
	public static function new_secret(): string {
		// Base64url of random bytes is the token encoding, not obfuscation.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- token encoding, see above.
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Hash a secret for storage. A slow hash adds nothing: the secret already has 256 bits of entropy.
	 *
	 * @param string $secret The secret.
	 * @return string 64 lowercase hex characters.
	 */
	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/**
	 * Join a link id and a secret into the token the user receives.
	 *
	 * @param int    $link_id The link row id.
	 * @param string $secret  The secret.
	 * @return string The token.
	 */
	public static function format( int $link_id, string $secret ): string {
		return $link_id . '.' . $secret;
	}

	/**
	 * Split a token. Anything that is not exactly `<id>.<43 base64url characters>` returns null.
	 *
	 * @param string $token The token from the request.
	 * @return array{id: int, secret: string}|null Null for any malformed token; no reason is given.
	 */
	public static function parse( string $token ): ?array {
		if ( 1 !== preg_match( self::PATTERN, $token, $matches ) ) {
			return null;
		}

		$id = (int) $matches[1];
		// An id too large for an int is cast to PHP_INT_MAX, which no longer matches the digits.
		if ( (string) $id !== $matches[1] ) {
			return null;
		}

		return array(
			'id'     => $id,
			'secret' => $matches[2],
		);
	}

	/**
	 * Check a secret against the stored hash in constant time.
	 *
	 * @param string $secret      The secret from the request.
	 * @param string $stored_hash The hash from the link row, or DUMMY_HASH when the id is unknown.
	 * @return bool True when the secret matches.
	 */
	public static function matches( string $secret, string $stored_hash ): bool {
		return hash_equals( $stored_hash, self::hash( $secret ) );
	}
}
