<?php
/**
 * The language chosen for a temporary user (SPEC §8 F8).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Locale;

use WP_Error;

/**
 * Lists the installed languages and checks a chosen one against that list. No hooks, no query, no write.
 */
final class LocaleChoice {

	public const SITE_DEFAULT = 'site-default';

	/**
	 * Installed locales, plus en_US when the site is not English (core's profile screen does the same).
	 *
	 * @return string[]
	 */
	public static function installed(): array {
		$list = array_values( array_filter( get_available_languages(), 'is_string' ) );
		if ( 'en_US' !== get_locale() && ! in_array( 'en_US', $list, true ) ) {
			$list[] = 'en_US';
		}
		return $list;
	}

	/**
	 * Turn the chosen value into the locale to store.
	 *
	 * The value is compared as it is: never trimmed, sanitised or used in a path or query.
	 *
	 * @param string $value Chosen value.
	 * @return string|WP_Error '' for the site default, or an installed locale.
	 */
	public static function resolve( string $value ): string|WP_Error {
		if ( self::SITE_DEFAULT === $value ) {
			return '';
		}
		if ( in_array( $value, self::installed(), true ) ) {
			return $value;
		}
		return new WP_Error( 'perftl_locale', __( 'Choose a language from the Language list.', 'performant-temporary-login' ) );
	}
}
