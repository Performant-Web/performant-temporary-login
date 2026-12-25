<?php
/**
 * Uninstall. Removes the tables, option, transients and event (SPEC §14); the work is in Lifecycle::uninstall().
 *
 * @package Performant\TemporaryLogin
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\TemporaryLogin\Autoloader::register( __DIR__ . '/src' );
Performant\TemporaryLogin\Lifecycle\Lifecycle::uninstall();
