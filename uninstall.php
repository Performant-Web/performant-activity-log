<?php
/**
 * Uninstall: drop the table, options and cron events unless the user keeps the log (SPEC §10).
 * What is removed is listed in src/Lifecycle.php.
 *
 * @package Performant\ActivityLog
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never ran on a site that fails the requirements, and its classes need PHP 8.
if ( Performant\ActivityLog\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\ActivityLog\Autoloader::register( __DIR__ . '/src' );
	Performant\ActivityLog\Lifecycle::uninstall();
}
