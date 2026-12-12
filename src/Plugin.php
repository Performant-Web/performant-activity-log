<?php
/**
 * Plugin entry point.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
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

		// Admin requests only: a front-end request never checks the schema version (SPEC §8).
		add_action( 'admin_init', array( Store::class, 'maybe_upgrade' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perflog_loaded' );
	}
}
