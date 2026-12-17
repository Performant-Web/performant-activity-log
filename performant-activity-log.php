<?php
/**
 * Plugin Name:       Performant Activity Log
 * Description:       Who changed what, and when: a fast WordPress activity log that never slows your site, never takes it down, and never floods your inbox.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-activity-log
 * Network:           true
 *
 * @package Performant\ActivityLog
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFLOG_VERSION', '0.1.0' );
define( 'PERFLOG_FILE', __FILE__ );
define( 'PERFLOG_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\ActivityLog\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\ActivityLog\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\ActivityLog\Autoloader::register( __DIR__ . '/src' );
require_once __DIR__ . '/src/functions.php';

// install() returns whether the table exists; activation ignores it: a failure shows on the log screen, never as a fatal.
register_activation_hook(
	__FILE__,
	static function (): void {
		Performant\ActivityLog\Store::install();
		Performant\ActivityLog\Pruner::schedule();
		Performant\ActivityLog\WeeklySummary::sync();
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		Performant\ActivityLog\Pruner::unschedule();
		Performant\ActivityLog\WeeklySummary::unschedule();
	}
);
add_action( 'plugins_loaded', array( Performant\ActivityLog\Plugin::class, 'boot' ) );
