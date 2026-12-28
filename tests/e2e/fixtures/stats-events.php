<?php
/**
 * Test-only: the events table for tests/e2e/accuracy.spec.ts. Run with
 * `wp eval-file <this file> seed|truth|drop`.
 *
 * - seed: empty the table and write a fixed list of events through Store::insert_many(), at fixed
 *   offsets from the site's local midnight (today, 2, 6, 8 and 40 days ago), so the 7- and 30-day windows differ.
 * - truth: print JSON worked out by this file's own SQL on the table, not through StoreStats: per
 *   window (7, 30) the events per local day and type, per type, the 10 most active users and the
 *   failed logins per day; and the Dashboard widget's 5 newest rows as "who: what".
 * - drop: empty the table.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';
$perflog_table  = Store::table();

if ( 'drop' === $perflog_action ) {
	$wpdb->query( 'TRUNCATE TABLE ' . $perflog_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	return;
}

$perflog_zone  = wp_timezone();
$perflog_today = new DateTimeImmutable( 'today', $perflog_zone );

if ( 'truth' === $perflog_action ) {
	$perflog_truth = array();
	foreach ( array( 7, 30 ) as $perflog_window ) {
		$perflog_truth[ (string) $perflog_window ] = perflog_truth_window( $perflog_window, $perflog_today );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$perflog_newest = $wpdb->get_results( 'SELECT user_label, summary FROM ' . $perflog_table . ' ORDER BY id DESC LIMIT 5', ARRAY_A );
	$perflog_truth['widget'] = array_map( static fn( $row ) => $row['user_label'] . ': ' . $row['summary'], (array) $perflog_newest );
	WP_CLI::line( (string) wp_json_encode( $perflog_truth ) );
	return;
}

if ( 'seed' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file stats-events.php seed|truth|drop' );
}

// The daily prune is due as soon as it is scheduled; put it off so a WP-Cron run cannot delete rows between assertions.
wp_clear_scheduled_hook( Pruner::HOOK );
wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Pruner::HOOK );
Store::install();
$wpdb->query( 'TRUNCATE TABLE ' . $perflog_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

// Days ago => events: type, action, user ID, label, extra data. Oldest first, so ids rise with time.
$perflog_plan = array(
	40 => array(
		array( 'plugin', 'installed', 9998, 'author_li', array() ),
		array( 'plugin', 'installed', 9998, 'author_li', array() ),
	),
	8  => array(
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'auth', 'login_failed', 0, 'System', array( 'count' => 5 ) ),
	),
	6  => array(
		array( 'setting', 'updated', 9999, 'editor_jo', array() ),
		array( 'setting', 'updated', 9999, 'editor_jo', array() ),
		array( 'auth', 'login_failed', 0, 'System', array( 'count' => 2 ) ),
	),
	2  => array(
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'auth', 'login_failed', 0, 'System', array( 'count' => 3 ) ),
		array( 'plugin', 'activated', 9998, 'author_li', array() ),
	),
	0  => array(
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'content', 'updated', 1, 'admin', array() ),
		array( 'auth', 'login_failed', 0, 'System', array( 'count' => 4 ) ),
		array( 'setting', 'updated', 9999, 'editor_jo', array() ),
	),
);

$perflog_events = array();
$perflog_n      = 0;
foreach ( $perflog_plan as $perflog_ago => $perflog_day ) {
	$perflog_midnight = $perflog_today->modify( "-{$perflog_ago} days" );
	foreach ( $perflog_day as $perflog_i => $perflog_event ) {
		++$perflog_n;
		$perflog_events[] = array(
			'ts'          => gmdate( 'Y-m-d H:i:s', $perflog_midnight->getTimestamp() + 8 * HOUR_IN_SECONDS + 10 * MINUTE_IN_SECONDS * $perflog_i ),
			'user_id'     => $perflog_event[2],
			'user_label'  => $perflog_event[3],
			'type'        => $perflog_event[0],
			'action'      => $perflog_event[1],
			'object_type' => 'seed',
			'object_id'   => (string) $perflog_n,
			'summary'     => sprintf( 'Seed event %02d', $perflog_n ),
			'data'        => $perflog_event[4],
		);
	}
}
Store::insert_many( $perflog_events );

/**
 * The figures for the last $days local days by this file's own SQL: one range query per day.
 *
 * @param int               $days  The window.
 * @param DateTimeImmutable $today Local midnight today.
 * @return array<string, mixed>
 */
function perflog_truth_window( int $days, DateTimeImmutable $today ): array {
	global $wpdb;
	$table  = Store::table();
	$result = array(
		'days'     => array(),
		'per_day'  => array(),
		'per_type' => array(),
		'users'    => array(),
		'failed'   => array(),
	);
	for ( $i = $days - 1; $i >= 0; $i-- ) {
		$start = $today->modify( "-{$i} days" );
		$end   = $start->modify( '+1 day' );
		$date  = $start->format( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$to    = gmdate( 'Y-m-d H:i:s', $end->getTimestamp() );

		$result['days'][]        = $date;
		$result['per_day'][ $date ] = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$types = $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS n FROM %i WHERE ts >= %s AND ts < %s GROUP BY type', $table, $from, $to ), ARRAY_A );
		foreach ( (array) $types as $row ) {
			$result['per_day'][ $date ][ $row['type'] ] = (int) $row['n'];
			$result['per_type'][ $row['type'] ]         = ( $result['per_type'][ $row['type'] ] ?? 0 ) + (int) $row['n'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$fails = $wpdb->get_col( $wpdb->prepare( "SELECT data FROM %i WHERE type = 'auth' AND action = 'login_failed' AND ts >= %s AND ts < %s", $table, $from, $to ) );
		$sum   = 0;
		foreach ( $fails as $json ) {
			$data = json_decode( (string) $json, true );
			$sum += (int) ( is_array( $data ) && isset( $data['count'] ) ? $data['count'] : 1 );
		}
		$result['failed'][ $date ] = $sum;
	}
	$since = gmdate( 'Y-m-d H:i:s', $today->modify( '-' . ( $days - 1 ) . ' days' )->getTimestamp() );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$users = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, MAX(user_label) AS label, COUNT(*) AS n FROM %i WHERE user_id > 0 AND ts >= %s GROUP BY user_id ORDER BY n DESC, user_id ASC LIMIT 10', $table, $since ), ARRAY_A );
	foreach ( (array) $users as $row ) {
		$result['users'][] = array( $row['label'], (int) $row['n'] );
	}
	return $result;
}
