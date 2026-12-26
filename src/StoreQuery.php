<?php
/**
 * The WHERE clause for reading the events table.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Turns Store::query() arguments into a prepared WHERE clause. Every filter is an equality or a
 * range on an indexed column (SPEC §7), except `search`.
 */
final class StoreQuery {

	/** Argument => column, for the exact-match string filters. */
	private const EQUALS = array(
		'type'        => 'type',
		'action'      => 'action',
		'ip'          => 'ip',
		'object_type' => 'object_type',
		'object_id'   => 'object_id',
	);

	/**
	 * The page of rows, newest first.
	 *
	 * @param string               $table Events table.
	 * @param array<string, mixed> $args  Filters (see where()), plus `per_page` (default 50, at most 100) and `page`.
	 */
	public static function rows_sql( string $table, array $args ): string {
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		// Not prepared again: where() is prepared already (a second pass would re-read the % of a
		// LIKE), the table name is ours, and the limits are ints.
		return "SELECT * FROM {$table} WHERE " . self::where( $args ) . " ORDER BY ts DESC, id DESC LIMIT {$per_page} OFFSET {$offset}";
	}

	/**
	 * The number of rows that match the filters.
	 *
	 * @param string               $table Events table.
	 * @param array<string, mixed> $args  Filters (see where()).
	 */
	public static function count_sql( string $table, array $args ): string {
		return "SELECT COUNT(*) FROM {$table} WHERE " . self::where( $args );
	}

	/**
	 * Each user and label that has events on this site, for the log screen's User filter.
	 *
	 * @param string $table Events table.
	 */
	public static function users_sql( string $table ): string {
		return "SELECT DISTINCT user_id, user_label FROM {$table} WHERE " . self::where( array() ) . ' ORDER BY user_label LIMIT 500';
	}

	/**
	 * The WHERE clause, prepared; `1=1` when nothing filters.
	 *
	 * @param array<string, mixed> $args {
	 *     Optional filters.
	 *
	 *     @type int    $user_id     Only this user's events.
	 *     @type int[]  $user_ids    Only these users' events; an empty list matches nothing.
	 *     @type string $type        Event type.
	 *     @type string $action      Event action.
	 *     @type string $ip          IP address, exactly as stored.
	 *     @type string $object_type Object type.
	 *     @type string $object_id   Object ID.
	 *     @type string $since       UTC `Y-m-d H:i:s`, inclusive.
	 *     @type string $until       UTC `Y-m-d H:i:s`, inclusive.
	 *     @type string $search      Text to find in the summary or the user label.
	 *     @type bool   $network     Every site's events, not only the current site's.
	 *     @type int    $id          Only the event with this ID (the primary key).
	 *     @type int    $before_id   Only events with a lower ID.
	 * }
	 */
	private static function where( array $args ): string {
		global $wpdb;
		$clauses = array( '1=1' );

		// On a single site every row is site 1, so the filter would only cost.
		if ( is_multisite() && empty( $args['network'] ) ) {
			$clauses[] = $wpdb->prepare( 'site_id = %d', get_current_blog_id() );
		}
		if ( isset( $args['user_id'] ) && '' !== $args['user_id'] ) {
			$clauses[] = $wpdb->prepare( 'user_id = %d', (int) $args['user_id'] );
		}
		if ( isset( $args['user_ids'] ) && is_array( $args['user_ids'] ) ) {
			$clauses[] = self::user_ids_clause( $args['user_ids'] );
		}
		if ( isset( $args['id'] ) ) {
			$clauses[] = $wpdb->prepare( 'id = %d', (int) $args['id'] );
		}
		if ( isset( $args['before_id'] ) ) {
			$clauses[] = $wpdb->prepare( 'id < %d', (int) $args['before_id'] );
		}
		foreach ( self::EQUALS as $arg => $column ) {
			if ( self::given( $args, $arg ) ) {
				$clauses[] = $wpdb->prepare( '%i = %s', $column, (string) $args[ $arg ] );
			}
		}
		if ( self::given( $args, 'since' ) ) {
			$clauses[] = $wpdb->prepare( 'ts >= %s', (string) $args['since'] );
		}
		if ( self::given( $args, 'until' ) ) {
			$clauses[] = $wpdb->prepare( 'ts <= %s', (string) $args['until'] );
		}
		if ( self::given( $args, 'search' ) ) {
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = $wpdb->prepare( '(summary LIKE %s OR user_label LIKE %s)', $like, $like );
		}
		return implode( ' AND ', $clauses );
	}

	/**
	 * The `user_id IN (…)` clause; `1=0` for an empty list, so no users means no rows.
	 *
	 * @param array<int|string, mixed> $ids User IDs.
	 */
	private static function user_ids_clause( array $ids ): string {
		global $wpdb;
		if ( empty( $ids ) ) {
			return '1=0';
		}
		$ids = array_map( 'intval', array_values( $ids ) );
		return $wpdb->prepare( 'user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are all %d.
	}

	/**
	 * Whether a string filter was given.
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @param string               $key  Argument name.
	 */
	private static function given( array $args, string $key ): bool {
		return isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== (string) $args[ $key ];
	}
}
