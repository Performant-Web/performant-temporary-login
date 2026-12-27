<?php
/**
 * Test-only: makes de_DE look installed, since the lab can't download a language (SPEC §6.7).
 * Copied into the tests site's mu-plugins by fakeLanguages() in tests/e2e/utils/debug-log.ts.
 *
 * @package Performant\TemporaryLogin
 */

add_filter(
	'get_available_languages',
	static function ( $languages ) {
		$languages   = is_array( $languages ) ? $languages : array();
		$languages[] = 'de_DE';
		return array_values( array_unique( $languages ) );
	}
);
