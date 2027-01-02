<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\TemporaryLogin
 */

$perftl_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perftl_tests_dir ) {
	$perftl_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perftl_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perftl_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perftl_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

// WooCommerce, when the site has it (bin/dev up with WOOCOMMERCE=on); its tests skip without it.
$perftl_woocommerce = dirname( __DIR__, 3 ) . '/woocommerce/woocommerce.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $perftl_woocommerce ) {
		if ( file_exists( $perftl_woocommerce ) ) {
			require $perftl_woocommerce;
		}
		require dirname( __DIR__, 2 ) . '/performant-temporary-login.php';
	}
);

// WooCommerce's tables in the test database, as its own test suite creates them.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// Headers are already sent in a test run: no session cookie at logout.
			add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		}
	}
);

require $perftl_tests_dir . '/includes/bootstrap.php';

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// wp-login.php defines these; the sign-in endpoint tests stand in for it.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- core's own names.
if ( ! function_exists( 'login_header' ) ) {
	/**
	 * Stand-in for wp-login.php's login_header().
	 *
	 * @param string $title   Page title.
	 * @param string $message HTML message.
	 */
	function login_header( $title = '', $message = '' ) {
		echo '<html><body><h1>' . esc_html( $title ) . '</h1>' . $message; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Stand-in for wp-login.php's login_footer().
	 */
	function login_footer() {
		echo '</body></html>';
	}
}
// phpcs:enable
