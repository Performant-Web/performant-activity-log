<?php
/**
 * The prune's bounded queries on the events table.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * DELETEs of a limited number of rows and the row count, for Pruner (SPEC §7, §8: never a full-table
 * DELETE). Errors never print: each query gives null on failure.
 */
final class StorePrune {

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the prune's bounded queries.

	/**
	 * Delete at most $limit rows older than $cutoff, oldest first (the prune; SPEC §8: never a
	 * full-table DELETE). Uses the ts index.
	 *
	 * @param string $cutoff UTC 'Y-m-d H:i:s'.
	 * @param int    $limit  Most rows to delete.
	 * @return int|null Rows deleted; null on a database error.
	 */
	public static function delete_older_than( string $cutoff, int $limit ): ?int {
		global $wpdb;
		return self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ts < %s ORDER BY ts LIMIT %d', Store::table(), $cutoff, $limit ) ) );
	}

	/**
	 * Delete at most $limit of the oldest rows beyond the newest $keep, by id (the primary key).
	 *
	 * @param int $keep  Rows to keep.
	 * @param int $limit Most rows to delete.
	 * @return int|null Rows deleted; null on a database error.
	 */
	public static function delete_beyond( int $keep, int $limit ): ?int {
		global $wpdb;
		$last = self::quietly( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', Store::table(), $keep ) ) );
		if ( null === $last || 0 === $last ) {
			return $last;
		}
		return self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d ORDER BY id LIMIT %d', Store::table(), $last, $limit ) ) );
	}

	/**
	 * The number of rows and the oldest ts ('' when empty), in one query.
	 *
	 * @return array{rows: int, oldest: string}|null Null on a database error.
	 */
	public static function counts(): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MIN(ts) AS oldest FROM %i', Store::table() ), ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		return is_array( $row ) ? array(
			'rows'   => (int) $row['n'],
			'oldest' => (string) $row['oldest'],
		) : null;
	}

	/**
	 * Run a query with errors kept out of the output and the log.
	 *
	 * @param callable():mixed $query Runs one query.
	 * @return int|null Its result as a number; null when the database gave an error or false.
	 */
	private static function quietly( callable $query ): ?int {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->flush();
		$result = $query();
		$wpdb->suppress_errors( $suppressed );
		return false === $result || '' !== $wpdb->last_error ? null : (int) $result;
	}

	// phpcs:enable
}
