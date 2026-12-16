<?php
/**
 * Test-only: the events table for tests/e2e/log-screen.spec.ts. Run with
 * `wp eval-file <this file> seed|drop|dump`.
 *
 * - seed: forget any failed write, put the daily prune off by a day, empty the table (creating it if needed), then write 55 known events
 *   through Store::insert_many().
 * - drop: drop the table, as a broken install would.
 * - dump: print the row count, then the rows one per line, newest id first: the
 *   report shows only the first lines, and a row written after the seed has the highest id.
 * - fail: record two events and flush them with the database refusing our INSERT (an unknown column),
 *   so the log screen shows the failed-write notice.
 * - error: print yes when a failed write is stored (perflog_write_error), else no.
 * - diff: add one more event, the newest: a page edit with a before/after diff of its title and text
 *   (tests/e2e/admin-visual.spec.ts opens its Details).
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'drop' === $perflog_action ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	return;
}

if ( 'dump' === $perflog_action ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$perflog_rows = $wpdb->get_results( 'SELECT id, ts, user_label, type, action, object_id, summary FROM ' . Store::table() . ' ORDER BY id DESC', ARRAY_A );
	WP_CLI::line( count( (array) $perflog_rows ) . ' rows' );
	foreach ( (array) $perflog_rows as $perflog_row ) {
		WP_CLI::line( implode( "\t", $perflog_row ) );
	}
	return;
}

if ( 'error' === $perflog_action ) {
	WP_CLI::line( is_array( get_option( Recorder::WRITE_ERROR_OPTION ) ) ? 'yes' : 'no' );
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

if ( 'diff' === $perflog_action ) {
	Store::insert_many(
		array(
			array(
				'ts'          => '2026-11-21 08:30:00',
				'user_id'     => 1,
				'user_label'  => 'admin',
				'type'        => 'content',
				'action'      => 'edited',
				'object_type' => 'page',
				'object_id'   => '7',
				'summary'     => 'Edited page “New page title”',
				'data'        => array(
					'diff' => array(
						'title'   => array(
							'old' => 'Old page title',
							'new' => 'New page title',
						),
						'content' => array(
							'old' => "First line\nOld page text",
							'new' => "First line\nNew page text",
						),
					),
				),
				'ip'          => '203.0.113.7',
				'ua_short'    => 'Firefox on Linux',
			),
		)
	);
	return;
}

if ( 'seed' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file log-events.php seed|drop|dump|fail|error|diff' );
}

delete_option( Recorder::WRITE_ERROR_OPTION );
// Put the daily prune off by a day (#87). It is due as soon as it is scheduled, and the oldest
// event below is past the 60-day retention (or a shorter one another spec saved), so a WP-Cron
// spawned by any page load in the spec would delete seeded rows between its assertions.
wp_clear_scheduled_hook( Pruner::HOOK );
wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Pruner::HOOK );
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
