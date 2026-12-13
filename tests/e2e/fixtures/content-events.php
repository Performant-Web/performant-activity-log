<?php
/**
 * Test-only: the events table for tests/e2e/content-events.spec.ts. Run with
 * `wp eval-file <this file> reset|read <post ID>`.
 *
 * - reset: empty the table (creating it if needed).
 * - read: print the content events for one post as JSON: action, summary and data, newest first.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'reset' === $perflog_action ) {
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	return;
}

if ( 'read' !== $perflog_action || ! isset( $args[1] ) ) {
	WP_CLI::error( 'Usage: wp eval-file content-events.php reset|read <post ID>' );
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'content',
	'object_type' => 'post',
	'object_id'   => (string) (int) $args[1],
);
foreach ( Store::query( $perflog_args )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'  => $perflog_row['action'],
		'summary' => $perflog_row['summary'],
		'data'    => $perflog_row['data'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
