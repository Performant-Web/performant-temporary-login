<?php
/**
 * Plugin entry point.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin;

use Performant\TemporaryLogin\Admin\AdminScreen;
use Performant\TemporaryLogin\Admin\Diagnostics;
use Performant\TemporaryLogin\Cli\Cli;
use Performant\TemporaryLogin\Cleanup\ExpiryCleaner;
use Performant\TemporaryLogin\Health\HealthTest;
use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Login\LoginEndpoint;
use Performant\TemporaryLogin\Privacy\Privacy;
use Performant\TemporaryLogin\Session\AccessLimiter;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_filter( 'wpmu_drop_tables', array( Lifecycle::class, 'drop_tables_on_site_delete' ), 10, 2 );

		LoginEndpoint::register();
		ExpiryCleaner::register();
		AccessLimiter::register();
		Privacy::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}

		if ( is_admin() ) {
			AdminScreen::register();
			HealthTest::register();
			Diagnostics::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perftl_loaded' );
	}
}
