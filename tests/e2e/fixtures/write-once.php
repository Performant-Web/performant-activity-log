<?php
/**
 * Test-only fixture for tests/e2e/org/write-once.spec.ts (performant-activity-log#82). tests/ never
 * ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It records one event on two kinds of request, and only when the plugin is active, so that with the
 * plugin inactive the same request does the same work without it:
 *
 * - a front-end request with `?perflog_write_once=1`: one `test`/`write_once` event at init;
 * - the single cron event `perflog_write_once_cron` (the spec schedules it): one
 *   `test`/`write_once_cron` event.
 *
 * @package Performant\ActivityLog
 */

add_action(
	'init',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a test-only switch, read only.
		if ( isset( $_GET['perflog_write_once'] ) && function_exists( 'perflog_record' ) ) {
			perflog_record(
				array(
					'type'    => 'test',
					'action'  => 'write_once',
					'summary' => 'Write-once test: a front-end request.',
				)
			);
		}
	}
);

add_action(
	'perflog_write_once_cron',
	static function () {
		if ( function_exists( 'perflog_record' ) ) {
			perflog_record(
				array(
					'type'    => 'test',
					'action'  => 'write_once_cron',
					'summary' => 'Write-once test: a cron event.',
				)
			);
		}
	}
);
