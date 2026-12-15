<?php
/**
 * Test-only: the events table for tests/e2e/login-events.spec.ts. Run with
 * `wp eval-file <this file> reset|read`.
 *
 * - reset: empty the table (creating it if needed), and make sure the user login_tester exists with
 *   the password LoginTester2026.
 * - read: print the auth events as JSON: action, object_id, data.count, summary and ip, newest first.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'reset' === $perflog_action ) {
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$perflog_user = get_user_by( 'login', 'login_tester' );
	if ( $perflog_user ) {
		wp_set_password( 'LoginTester2026', $perflog_user->ID );
	} else {
		wp_insert_user(
			array(
				'user_login' => 'login_tester',
				'user_email' => 'login_tester@example.com',
				'user_pass'  => 'LoginTester2026',
				'role'       => 'subscriber',
			)
		);
	}
	return;
}

if ( 'read' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file login-events.php reset|read' );
}

$perflog_rows = array();
foreach ( Store::query( array( 'type' => 'auth' ) )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'    => $perflog_row['action'],
		'object_id' => $perflog_row['object_id'],
		'count'     => $perflog_row['data']['count'] ?? null,
		'summary'   => $perflog_row['summary'],
		'ip'        => $perflog_row['ip'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
