<?php
/**
 * The public developer API (F6). Check function_exists( 'perflog_record' ) before calling it, so
 * your code still runs when this plugin is not active.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'perflog_record' ) ) {
	/**
	 * Record an activity log event. It is held in memory and written once, at the end of the request.
	 *
	 * @param array<string, mixed> $event {
	 *     The event.
	 *
	 *     @type string     $type        Required. 1-40 characters of a-z, 0-9, _ and -: one of
	 *                                   Recorder::TYPES, or your own.
	 *     @type string     $action      Required. Same characters, for example 'updated'.
	 *     @type string     $summary     Required. One line of plain text.
	 *     @type string     $object_type Optional. For example 'post'.
	 *     @type string|int $object_id   Optional. For example the post ID or the option name.
	 *     @type array      $data        Optional. Details; secrets are masked before anything is kept.
	 *     @type int        $user_id     Optional. Defaults to the current user.
	 *     @type string     $user_label  Optional. Defaults to the user's display name, or WP-CLI, Cron
	 *                                   or System.
	 * }
	 */
	function perflog_record( array $event ): void {
		Recorder::record( $event );
	}
}
