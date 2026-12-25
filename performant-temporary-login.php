<?php
/**
 * Plugin Name:       Performant Temporary Login
 * Description:       Give a support person a sign-in link for a set time, with a role, an expiry and a log. Revoke it at once. No password is shared.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-temporary-login
 *
 * @package Performant\TemporaryLogin
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFTL_VERSION', '0.1.0' );
define( 'PERFTL_FILE', __FILE__ );
define( 'PERFTL_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\TemporaryLogin\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\TemporaryLogin\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\TemporaryLogin\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\TemporaryLogin\Lifecycle\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\TemporaryLogin\Lifecycle\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\TemporaryLogin\Plugin::class, 'boot' ) );

// Not on plugins_loaded: the filter must be in place before any other plugin asks for the current user (SPEC §13).
( new Performant\TemporaryLogin\Session\SessionEnforcer( new Performant\TemporaryLogin\Links\LinkRepository() ) )->register();
