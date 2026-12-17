<?php
/**
 * The weekly summary's bounded queries on the events table.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * A week's figures for the summary email (F8, SPEC §7): counts per type, failed logins, the most
 * active users and the newest plugin and theme changes. Four queries at most, each on the (ts) or
 * (type, ts) index; one when the week is empty. The whole table: on multisite, every site.
 */
final class StoreSummary {

	/** Most users listed. */
	public const USERS = 5;

	/** Most plugin and theme changes listed. */
	public const EXTENSIONS = 20;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the summary's bounded queries.

	/**
	 * The week's figures. Errors never print.
	 *
	 * @param string $since UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $until UTC 'Y-m-d H:i:s', inclusive.
	 * @return array{total: int, types: array<string, int>, failed_logins: int, users: array<int, array{0: string, 1: int}>, extensions: array<int, array{0: string, 1: string, 2: string, 3: string}>}|null
	 *         Null when a query fails, as when the table is missing.
	 */
	public static function week( string $since, string $until ): ?array {
		global $wpdb;
		$table = Store::table();
		$types = self::quietly( static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS n FROM %i WHERE ts BETWEEN %s AND %s GROUP BY type', $table, $since, $until ), ARRAY_A ) );
		if ( null === $types ) {
			return null;
		}
		$week = array(
			'total'         => 0,
			'types'         => array(),
			'failed_logins' => 0,
			'users'         => array(),
			'extensions'    => array(),
		);
		foreach ( $types as $row ) {
			$week['types'][ (string) $row['type'] ] = (int) $row['n'];
		}
		$week['total'] = array_sum( $week['types'] );
		if ( 0 === $week['total'] ) {
			return $week;
		}
		$failed     = isset( $week['types']['auth'] ) ? self::failed_logins( $since, $until ) : 0;
		$users      = self::users( $since, $until );
		$extensions = isset( $week['types']['plugin'] ) || isset( $week['types']['theme'] ) ? self::extensions( $since, $until ) : array();
		if ( null === $failed || null === $users || null === $extensions ) {
			return null;
		}
		return array_merge( $week, compact( 'users', 'extensions' ), array( 'failed_logins' => $failed ) );
	}

	/**
	 * The attempts in the week's failed-login rows: each row's data.count (the collapse), or 1.
	 *
	 * @param string $since UTC, inclusive.
	 * @param string $until UTC, inclusive.
	 */
	private static function failed_logins( string $since, string $until ): ?int {
		global $wpdb;
		$rows = self::quietly( static fn() => $wpdb->get_results( $wpdb->prepare( "SELECT COALESCE(SUM(CAST(COALESCE(JSON_EXTRACT(data, '$.count'), 1) AS UNSIGNED)), 0) AS n FROM %i WHERE type = 'auth' AND ts BETWEEN %s AND %s AND action = 'login_failed'", Store::table(), $since, $until ), ARRAY_A ) );
		return null === $rows ? null : (int) ( $rows[0]['n'] ?? 0 );
	}

	/**
	 * The users with the most events, by count descending, then label. WP-CLI, Cron and System
	 * (user_id 0) are not users.
	 *
	 * @param string $since UTC, inclusive.
	 * @param string $until UTC, inclusive.
	 * @return array<int, array{0: string, 1: int}>|null
	 */
	private static function users( string $since, string $until ): ?array {
		global $wpdb;
		$rows = self::quietly( static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT MAX(user_label) AS label, COUNT(*) AS n FROM %i WHERE ts BETWEEN %s AND %s AND user_id > 0 GROUP BY user_id ORDER BY n DESC, label ASC LIMIT %d', Store::table(), $since, $until, self::USERS ), ARRAY_A ) );
		return null === $rows ? null : array_map( static fn( array $row ): array => array( (string) $row['label'], (int) $row['n'] ), $rows );
	}

	/**
	 * The newest plugin and theme changes: type, action, and the name and version from data.
	 *
	 * @param string $since UTC, inclusive.
	 * @param string $until UTC, inclusive.
	 * @return array<int, array{0: string, 1: string, 2: string, 3: string}>|null
	 */
	private static function extensions( string $since, string $until ): ?array {
		global $wpdb;
		$rows = self::quietly( static fn() => $wpdb->get_results( $wpdb->prepare( "SELECT type, action, data FROM %i WHERE type IN ('plugin', 'theme') AND ts BETWEEN %s AND %s ORDER BY ts DESC, id DESC LIMIT %d", Store::table(), $since, $until, self::EXTENSIONS ), ARRAY_A ) );
		if ( null === $rows ) {
			return null;
		}
		return array_map(
			static function ( array $row ): array {
				$data = json_decode( (string) $row['data'], true );
				$data = is_array( $data ) ? $data : array();
				return array( (string) $row['type'], (string) $row['action'], (string) ( $data['name'] ?? '' ), (string) ( $data['version'] ?? '' ) );
			},
			$rows
		);
	}

	/**
	 * Run a query with errors kept out of the output and the log.
	 *
	 * @param callable():mixed $query Runs one get_results().
	 * @return array<int, array<string, mixed>>|null Its rows; null when the database gave an error.
	 */
	private static function quietly( callable $query ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->flush();
		$rows = $query();
		$wpdb->suppress_errors( $suppressed );
		return is_array( $rows ) && '' === $wpdb->last_error ? $rows : null;
	}

	// phpcs:enable
}
