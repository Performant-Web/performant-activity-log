<?php
/**
 * Test-only: the events table for tests/e2e/log-screen.spec.ts. Run with
 * `wp eval-file <this file> seed|drop`.
 *
 * - seed: forget any failed write, empty the table (creating it if needed), then write 55 known events
 *   through Store::insert_many().
 * - drop: drop the table, as a broken install would.
 * - fail: record two events and flush them with the database refusing our INSERT (an unknown column),
 *   so the log screen shows the failed-write notice.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'drop' === $perflog_action ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	return;
}

if ( 'fail' === $perflog_action ) {
	foreach ( array( 'Lost one', 'Lost two' ) as $perflog_summary ) {
		perflog_record(
			array(
				'type'    => 'content',
				'action'  => 'updated',
				'summary' => $perflog_summary,
			)
		);
	}
	add_filter(
		'query',
		static function ( $sql ) {
			$insert = 'INSERT INTO `' . Store::table() . '` (ts,';
			return str_starts_with( (string) $sql, $insert ) ? str_replace( '(ts,', '(no_such_column,', (string) $sql ) : $sql;
		}
	);
	Recorder::flush();
	return;
}

if ( 'seed' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file log-events.php seed|drop|fail' );
}

delete_site_option( Recorder::WRITE_ERROR_OPTION );
Store::install();
$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

// 53 content edits by admin, an hour apart from 2026-11-10; the oldest event is a plugin
// activation on 2026-10-01; the newest a settings change by editor_jo on 2026-11-20.
$perflog_events = array();
for ( $perflog_i = 1; $perflog_i <= 53; $perflog_i++ ) {
	$perflog_events[] = array(
		'ts'          => gmdate( 'Y-m-d H:i:s', strtotime( '2026-11-10 00:00:00 UTC' ) + HOUR_IN_SECONDS * $perflog_i ),
		'user_id'     => 1,
		'user_label'  => 'admin',
		'type'        => 'content',
		'action'      => 'updated',
		'object_type' => 'post',
		'object_id'   => (string) $perflog_i,
		'summary'     => sprintf( 'Updated “Post %02d”', $perflog_i ),
		'data'        => array( 'status' => 'publish' ),
		'ip'          => '203.0.113.7',
		'ua_short'    => 'Firefox on Linux',
	);
}
$perflog_events[] = array(
	'ts'          => '2026-10-01 12:00:00',
	'user_id'     => 0,
	'user_label'  => 'WP-CLI',
	'type'        => 'plugin',
	'action'      => 'activated',
	'object_type' => 'plugin',
	'object_id'   => 'akismet/akismet.php',
	'summary'     => 'Activated Akismet Anti-spam',
	'data'        => array( 'version' => '5.3' ),
);
$perflog_events[] = array(
	'ts'          => '2026-11-20 09:00:00',
	'user_id'     => 9999,
	'user_label'  => 'editor_jo',
	'type'        => 'setting',
	'action'      => 'updated',
	'object_type' => 'option',
	'object_id'   => 'blogname',
	'summary'     => 'Changed the site title',
	'data'        => array(
		'option' => 'blogname',
		'before' => 'My site',
		'after'  => 'Our site',
	),
	'ip'          => '198.51.100.4',
	'ua_short'    => 'Safari on macOS',
);
Store::insert_many( $perflog_events );
