<?php
/**
 * Test-only: the events table for tests/e2e/plugin-events.spec.ts. Run with
 * `wp eval-file <this file> reset|read <plugin file>`.
 *
 * - reset: deactivate the plugin without an event, then empty the table (creating it if needed).
 * - read: print the plugin events for one plugin file as JSON: action, summary and data, newest first.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';
$perflog_file   = $args[1] ?? '';

if ( ! in_array( $perflog_action, array( 'reset', 'read' ), true ) || '' === $perflog_file ) {
	WP_CLI::error( 'Usage: wp eval-file plugin-events.php reset|read <plugin file>' );
}

if ( 'reset' === $perflog_action ) {
	deactivate_plugins( $perflog_file, true );
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	return;
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'plugin',
	'object_type' => 'plugin',
	'object_id'   => $perflog_file,
);
foreach ( Store::query( $perflog_args )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'  => $perflog_row['action'],
		'summary' => $perflog_row['summary'],
		'data'    => $perflog_row['data'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
