<?php
/**
 * Constants and WP-CLI stubs PHPStan can't see (they exist at runtime only).
 *
 * @package Performant\TemporaryLogin
 */

namespace {
	define( 'WP_UNINSTALL_PLUGIN', 'performant-temporary-login/performant-temporary-login.php' );

	// phpcs:disable
	class WP_CLI {
		public static function add_command( string $name, $callable ): bool { return true; }
		public static function line( string $text ): void {}
		public static function success( string $text ): void {}
		public static function warning( string $text ): void {}
		public static function error( string $text ): void {}
	}
	// phpcs:enable
}

namespace WP_CLI\Utils {
	/**
	 * Print rows in a format.
	 *
	 * @param string                  $format Format.
	 * @param array<int,array<mixed>> $items  Items.
	 * @param array<int,string>       $fields Fields.
	 */
	function format_items( $format, $items, $fields ) {} // phpcs:ignore
}
