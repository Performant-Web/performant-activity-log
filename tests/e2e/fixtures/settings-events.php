<?php
/**
 * Test-only: the events table and the site title for tests/e2e/settings-events.spec.ts. Run with
 * `wp eval-file <this file> reset|read [title]`.
 *
 * - reset <title>: set the site title, then empty the table (creating it if needed), so the change
 *   made here is not in it. Prints the title before.
 * - read: print the setting events for blogname as JSON: action, summary, user and data, newest first.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'reset' === $perflog_action && isset( $args[1] ) ) {
	$perflog_before = (string) get_option( 'blogname' );
	update_option( 'blogname', $args[1] );
	// This WP-CLI run's own event is not the test's: write it now, before the table is emptied.
	Recorder::flush();
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line( $perflog_before );
	return;
}

if ( 'read' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file settings-events.php reset <title>|read' );
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'setting',
	'object_type' => 'option',
	'object_id'   => 'blogname',
);
foreach ( Store::query( $perflog_args )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'     => $perflog_row['action'],
		'summary'    => $perflog_row['summary'],
		'user_label' => $perflog_row['user_label'],
		'data'       => $perflog_row['data'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
