<?php
/**
 * The large fixture (SPEC §9, QUALITY §4): 200,000 events over 120 days, from a fixed seed.
 *
 * On the dev site, it empties the events table, then fills it:
 *
 *     bin/dev wp eval-file tests/fixtures/large-events.php [newest] [clear]
 *
 * `newest` is the newest event's UTC time (default 2026-12-01 00:00:00), so two runs give the same
 * rows; `clear` only empties the table. It prints the seconds taken and the checksum of the rows'
 * type, action and ts. LargeFixtureTest loads this file and calls perflog_large_fixture_build().
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Listeners\Content;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

const PERFLOG_LARGE_FIXTURE_ROWS   = 200000;
const PERFLOG_LARGE_FIXTURE_DAYS   = 120;
const PERFLOG_LARGE_FIXTURE_USERS  = 50;
const PERFLOG_LARGE_FIXTURE_CHUNK  = 1000;
const PERFLOG_LARGE_FIXTURE_NEWEST = '2026-12-01 00:00:00';

/**
 * Fill the events table, oldest first, as a live log grows: ids follow ts. Multi-row INSERTs of
 * PERFLOG_LARGE_FIXTURE_CHUNK rows through Store::insert_many().
 *
 * @param int $newest Unix time of the newest event.
 * @param int $rows   How many rows.
 * @return int Rows written.
 */
function perflog_large_fixture_build( int $newest, int $rows = PERFLOG_LARGE_FIXTURE_ROWS ): int {
	$times   = perflog_large_fixture_times( $newest, $rows );
	$written = 0;
	foreach ( array_chunk( $times, PERFLOG_LARGE_FIXTURE_CHUNK, true ) as $chunk ) {
		$batch = array();
		foreach ( $chunk as $i => $time ) {
			$batch[] = perflog_large_fixture_event( $i, $time );
		}
		$written += Store::insert_many( $batch );
	}
	return $written;
}

/**
 * The events' times, oldest first, from a fixed seed: spread over PERFLOG_LARGE_FIXTURE_DAYS days.
 *
 * @param int $newest Unix time of the newest event.
 * @param int $rows   How many.
 * @return int[]
 */
function perflog_large_fixture_times( int $newest, int $rows ): array {
	// phpcs:disable WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand, WordPress.WP.AlternativeFunctions.rand_mt_rand -- a fixed seed, so every run builds the same rows.
	mt_srand( 200000 );
	$span  = PERFLOG_LARGE_FIXTURE_DAYS * DAY_IN_SECONDS;
	$times = array();
	for ( $i = 0; $i < $rows; $i++ ) {
		$times[] = $newest - mt_rand( 0, $span );
	}
	mt_srand();
	// phpcs:enable
	sort( $times );
	return $times;
}

/**
 * Event number $i: every type in turn, 50 users, a quarter with a content diff. Derived from $i
 * alone, so it does not depend on the order rows are made in.
 *
 * @param int $i    Event number.
 * @param int $time Unix time.
 * @return array<string, mixed>
 */
function perflog_large_fixture_event( int $i, int $time ): array {
	$types   = Recorder::TYPES;
	$actions = array( 'updated', 'created', 'deleted', 'login', 'activated' );
	$user    = 1 + ( $i * 7 ) % PERFLOG_LARGE_FIXTURE_USERS;
	return array(
		'ts'          => gmdate( 'Y-m-d H:i:s', $time ),
		'user_id'     => $user,
		'user_label'  => 'user_' . $user,
		'type'        => $types[ $i % count( $types ) ],
		'action'      => $actions[ intdiv( $i, count( $types ) ) % count( $actions ) ],
		'object_type' => 'post',
		'object_id'   => (string) ( 1 + ( $i * 13 ) % 2000 ),
		'summary'     => 'Event ' . $i,
		'data'        => 0 === $i % 4 ? perflog_large_fixture_diff( $i ) : array( 'option' => 'blogname' ),
		'ip'          => '203.0.113.' . ( $i % 250 ),
		'ua_short'    => 'Firefox on Linux',
		'site_id'     => 1,
	);
}

/**
 * A content edit's data with a title and text diff, as Listeners\Content stores it.
 *
 * @param int $i Event number.
 * @return array<string, mixed>
 */
function perflog_large_fixture_diff( int $i ): array {
	$text = "<!-- wp:paragraph -->\n<p>Paragraph %s of event $i, with a few words to compare.</p>\n<!-- /wp:paragraph -->\n";
	return array(
		'post_type' => 'post',
		'changed'   => array( 'post_title', 'post_content' ),
		'diff'      => array(
			'post_title'   => Content::pair( "Old title $i", "New title $i" ),
			'post_content' => Content::pair( str_repeat( sprintf( $text, 'before' ), 5 ), str_repeat( sprintf( $text, 'after' ), 5 ) ),
		),
	);
}

/**
 * The table's rows and a checksum of their type, action and ts, in one query, independent of ids.
 *
 * @return array{rows: int, checksum: string}
 */
function perflog_large_fixture_checksum(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the fixture's own check.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(CRC32(CONCAT_WS('|', type, action, ts))) AS sum, BIT_XOR(CRC32(CONCAT_WS('|', type, action, ts))) AS x FROM %i", Store::table() ), ARRAY_A );
	return array(
		'rows'     => (int) ( $row['n'] ?? 0 ),
		'checksum' => md5( ( $row['n'] ?? '' ) . ':' . ( $row['sum'] ?? '' ) . ':' . ( $row['x'] ?? '' ) ),
	);
}

/**
 * Empty the events table (the dev site's; never run by the plugin).
 */
function perflog_large_fixture_clear(): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the fixture starts from an empty table.
	$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Store::table() ) );
}

if ( defined( 'WP_CLI' ) && WP_CLI && isset( $args ) && is_array( $args ) ) {
	if ( ! Store::exists() && ! Store::install() ) {
		WP_CLI::error( 'The events table is missing and could not be created.' );
	}
	perflog_large_fixture_clear();
	if ( in_array( 'clear', $args, true ) ) {
		WP_CLI::success( 'Emptied the events table.' );
		return;
	}
	$perflog_newest = (int) strtotime( ( $args[0] ?? PERFLOG_LARGE_FIXTURE_NEWEST ) . ' UTC' );
	$perflog_start  = microtime( true );
	$perflog_rows   = perflog_large_fixture_build( $perflog_newest );
	$perflog_sum    = perflog_large_fixture_checksum();
	WP_CLI::log( sprintf( 'large fixture: %d rows in %.1f s, checksum %s', $perflog_sum['rows'], microtime( true ) - $perflog_start, $perflog_sum['checksum'] ) );
	if ( PERFLOG_LARGE_FIXTURE_ROWS !== $perflog_rows ) {
		WP_CLI::error( sprintf( 'Wrote %d of %d rows: %s', $perflog_rows, PERFLOG_LARGE_FIXTURE_ROWS, Store::write_error() ) );
	}
}
