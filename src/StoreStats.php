<?php
/**
 * The Statistics tab's bounded queries on the events table.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

use DateTimeImmutable;

/**
 * The figures for the last 7, 30 or 90 days (F17, SPEC §7): events per day and type, the most active
 * users and failed logins per day. Three queries at most, each bounded by `ts >= <since>` on the (ts)
 * or (type, ts) index. The current site's rows, as the Log tab shows.
 *
 * Days are UTC day buckets turned into the site's local days with the site's current UTC offset.
 * A daylight-saving change inside the window moves at most an hour of events to the neighbouring day.
 */
final class StoreStats {

	/** Most users listed. */
	public const USERS = 10;

	/** The windows offered, in days. */
	public const WINDOWS = array( 7, 30, 90 );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the statistics' bounded queries.

	/**
	 * The figures for the last $days local days, today included.
	 *
	 * @param int $days 7, 30 or 90; anything else reads as 30. Lowered to the retention setting.
	 * @return array{days: list<string>, per_day: array<string, array<string, int>>, per_type: array<string, int>, users: list<array{user_id: int, user_label: string, count: int}>, failed_logins: array<string, int>, total: int}|null
	 *         Null when a query fails, as when the table is missing.
	 */
	public static function window( int $days ): ?array {
		$days = in_array( $days, self::WINDOWS, true ) ? $days : 30;
		$days = max( 1, min( $days, Settings::get( 'retention_days' ) ) );

		$zone   = wp_timezone();
		$first  = ( new DateTimeImmutable( 'today', $zone ) )->modify( '-' . ( $days - 1 ) . ' days' );
		$since  = gmdate( 'Y-m-d H:i:s', $first->getTimestamp() );
		$offset = $zone->getOffset( new DateTimeImmutable( 'now', $zone ) );

		$dates = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$dates[] = $first->modify( "+{$i} days" )->format( 'Y-m-d' );
		}
		$blank = array_fill_keys( $dates, array() );

		$rows = self::run( 'SELECT DATE(DATE_ADD(ts, INTERVAL %d SECOND)) AS d, type, COUNT(*) AS n FROM %i WHERE ts >= %s' . self::site() . ' GROUP BY d, type', $offset, Store::table(), $since );
		if ( null === $rows ) {
			return null;
		}
		$per_day  = $blank;
		$per_type = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $per_day[ $row['d'] ] ) ) {
				continue; // An hour either side of the window, when the offset changed.
			}
			$per_day[ $row['d'] ][ $row['type'] ] = (int) $row['n'];
			$per_type[ $row['type'] ]             = ( $per_type[ $row['type'] ] ?? 0 ) + (int) $row['n'];
		}
		$total = array_sum( $per_type );
		$stats = array(
			'days'          => $dates,
			'per_day'       => $per_day,
			'per_type'      => self::ranked( $per_type ),
			'users'         => array(),
			'failed_logins' => array_fill_keys( $dates, 0 ),
			'total'         => $total,
		);
		if ( 0 === $total ) {
			return $stats;
		}
		$users = self::users( $since );
		$fails = isset( $per_type['auth'] ) ? self::failed_logins( $since, $offset ) : array();
		if ( null === $users || null === $fails ) {
			return null;
		}
		foreach ( $fails as $date => $n ) {
			if ( isset( $stats['failed_logins'][ $date ] ) ) {
				$stats['failed_logins'][ $date ] = $n;
			}
		}
		$stats['users'] = $users;
		return $stats;
	}

	/**
	 * Sort counts descending, then by name.
	 *
	 * @param array<string, int> $counts Name => count.
	 * @return array<string, int>
	 */
	private static function ranked( array $counts ): array {
		uksort(
			$counts,
			static fn( $a, $b ): int => array( $counts[ $b ], $a ) <=> array( $counts[ $a ], $b )
		);
		return $counts;
	}

	/**
	 * The users with the most events; user_id 0 (WP-CLI, Cron, System) is not a user.
	 *
	 * @param string $since UTC, inclusive.
	 * @return list<array{user_id: int, user_label: string, count: int}>|null
	 */
	private static function users( string $since ): ?array {
		$rows = self::run( 'SELECT user_id, MAX(user_label) AS label, COUNT(*) AS n FROM %i WHERE ts >= %s AND user_id > 0' . self::site() . ' GROUP BY user_id ORDER BY n DESC, label ASC LIMIT %d', Store::table(), $since, self::USERS );
		if ( null === $rows ) {
			return null;
		}
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'user_id'    => (int) $row['user_id'],
				'user_label' => (string) $row['label'],
				'count'      => (int) $row['n'],
			);
		}
		return $list;
	}

	/**
	 * The failed attempts per local day: each row's data.count (the collapse), or 1.
	 *
	 * @param string $since  UTC, inclusive.
	 * @param int    $offset Seconds from UTC.
	 * @return array<string, int>|null
	 */
	private static function failed_logins( string $since, int $offset ): ?array {
		$rows = self::run( "SELECT DATE(DATE_ADD(ts, INTERVAL %d SECOND)) AS d, SUM(CAST(COALESCE(JSON_EXTRACT(data, '$.count'), 1) AS UNSIGNED)) AS n FROM %i WHERE type = 'auth' AND action = 'login_failed' AND ts >= %s" . self::site() . ' GROUP BY d', $offset, Store::table(), $since );
		if ( null === $rows ) {
			return null;
		}
		return array_column( array_map( static fn( array $row ): array => array( $row['d'], (int) $row['n'] ), $rows ), 1, 0 );
	}

	/**
	 * The multisite clause: this site's rows only.
	 */
	private static function site(): string {
		return is_multisite() ? ' AND site_id = ' . (int) get_current_blog_id() : '';
	}

	/**
	 * Prepare and run a query with errors kept out of the output and the log.
	 *
	 * @param string $sql  Query with placeholders.
	 * @param mixed  ...$args Values.
	 * @return array<int, array<string, mixed>>|null Its rows; null when the database gave an error.
	 */
	private static function run( string $sql, ...$args ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->flush();
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- built from fixed fragments.
		$wpdb->suppress_errors( $suppressed );
		return is_array( $rows ) && '' === $wpdb->last_error ? $rows : null;
	}

	// phpcs:enable
}
