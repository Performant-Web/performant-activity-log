<?php
/**
 * The events table: create it, write a batch in one statement, read it with filters, prune it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * One table for the whole network, `{base_prefix}perflog_events` (SPEC §7). Reads build their WHERE
 * clause with StoreQuery.
 */
final class Store {

	/** Bump when the schema below or the version's storage changes (2: autoloaded on a single site); admin requests run install() when the stored value differs. */
	public const DB_VERSION = '2';

	public const VERSION_OPTION = 'perflog_db_version';

	/**
	 * The database's error from the last install() that could not create the table, for Repair.
	 *
	 * @var string
	 */
	private static string $install_error = '';

	/**
	 * The database's error from the last write that wrote fewer rows than it was given.
	 *
	 * @var string
	 */
	private static string $write_error = '';

	/** Column => maximum length in characters, for the string columns of an event row. */
	private const STRING_COLUMNS = array(
		'ts'          => 19,
		'user_label'  => 100,
		'type'        => 40,
		'action'      => 40,
		'object_type' => 40,
		'object_id'   => 191,
		'summary'     => 255,
		'ip'          => 45,
		'ua_short'    => 100,
	);

	/**
	 * The table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'perflog_events';
	}

	/**
	 * Create or update the table and check that it exists; only then record the schema version, so
	 * maybe_upgrade() tries again after a failure. Safe to run more than once. Never prints: the
	 * database's reason is kept for install_error().
	 *
	 * @return bool Whether the table exists.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table      = self::table();
		$charset    = $wpdb->get_charset_collate();
		$suppressed = $wpdb->suppress_errors( true );
		// dbDelta's format: one column per line, two spaces after PRIMARY KEY, lower-case types.
		dbDelta(
			"CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL auto_increment,
ts datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL default 0,
user_label varchar(100) NOT NULL default '',
type varchar(40) NOT NULL default '',
action varchar(40) NOT NULL default '',
object_type varchar(40) NOT NULL default '',
object_id varchar(191) NOT NULL default '',
summary varchar(255) NOT NULL default '',
data longtext NULL,
ip varchar(45) NOT NULL default '',
ua_short varchar(100) NOT NULL default '',
site_id bigint(20) unsigned NOT NULL default 1,
PRIMARY KEY  (id),
KEY ts (ts),
KEY user_ts (user_id,ts),
KEY type_ts (type,ts),
KEY object (object_type,object_id)
) {$charset};"
		);
		// Read before exists(): its SHOW TABLES clears it.
		self::$install_error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		if ( ! self::exists() ) {
			return false;
		}
		self::$install_error = '';
		if ( is_multisite() ) {
			update_site_option( self::VERSION_OPTION, self::DB_VERSION );
			return true;
		}
		// Autoloaded, so admin_init's check reads it from memory: +0 queries on admin screens (SPEC §8).
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		return true;
	}

	/**
	 * The database's error from the last install() that could not create the table; '' when it
	 * gave none or the table exists.
	 */
	public static function install_error(): string {
		return self::$install_error;
	}

	/**
	 * The database's error from the last failed insert_many(); '' when none failed or it gave none.
	 */
	public static function write_error(): string {
		return self::$write_error;
	}

	/**
	 * Run install() when the stored schema version differs from the code's. Hooked on admin_init only,
	 * so a front-end request never checks. The first read is autoloaded, so it costs no query (SPEC §8):
	 * on a single site it is the version itself; on multisite it is this site's copy of the network
	 * option, which stays the source of truth (the table is network-wide) and is read only until the
	 * copy is current. The copy is written only once the table exists, so a failed install tries again.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		$current = self::DB_VERSION === get_site_option( self::VERSION_OPTION ) || self::install();
		if ( $current && is_multisite() ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Whether the table exists, for the Repair button on the log screen.
	 */
	public static function exists(): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live check is the point.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Write events in one multi-row INSERT. No query for an empty list. Never prints: when fewer rows
	 * are written than given, the database's reason is kept for write_error() and the caller decides
	 * (Recorder notes it unless the table is missing: SPEC §7).
	 *
	 * @param array<int, array<string, mixed>> $events Event rows (see row()).
	 * @return int Rows written.
	 */
	public static function insert_many( array $events ): int {
		global $wpdb;
		if ( array() === $events ) {
			return 0;
		}

		$placeholders = array();
		$values       = array();
		foreach ( $events as $event ) {
			$placeholders[] = '(%s, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d)';
			array_push( $values, ...array_values( self::row( $event ) ) );
		}
		$sql = 'INSERT INTO %i (ts, user_id, user_label, type, action, object_type, object_id, summary, data, ip, ua_short, site_id) VALUES '
			. implode( ', ', $placeholders );

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10, 2 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the placeholders are built above.
		$written = $wpdb->query( $wpdb->prepare( $sql, self::table(), ...$values ) );
		remove_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10 );
		$written = is_int( $written ) ? $written : 0;
		if ( $written < count( $events ) ) {
			self::$write_error = (string) $wpdb->last_error;
		}
		$wpdb->suppress_errors( $suppressed );
		return $written;
	}

	/**
	 * Our table's charset, for wpdb while we write to it (hooked on pre_get_table_charset around the
	 * write only). A write holding non-ASCII text makes wpdb check it against the table's charset,
	 * which it looks up with a SHOW FULL COLUMNS query once per request: a second query for every
	 * write (SPEC §5.2). The table was created with the connection's charset (install()), and row()
	 * already made every string valid UTF-8 that fits its column, so that charset is the answer.
	 *
	 * @param mixed  $charset The charset so far, or null.
	 * @param string $table   The table being checked.
	 * @return mixed
	 */
	public static function table_charset( $charset, $table ) {
		global $wpdb;
		return null === $charset && self::table() === $table && '' !== $wpdb->charset ? $wpdb->charset : $charset;
	}

	/**
	 * Fold an event into the newest row from the last $seconds that has the same values in the
	 * $columns: add 1 to its data.count, set its ts and its summary. When there is no such
	 * row, insert the event with a count of 1. Two queries: the lookup, then the update or insert.
	 * The update only applies to the data it read, so a concurrent bump starts a row of its own
	 * rather than losing a count.
	 *
	 * @param string[]             $columns Columns to match, from those in row().
	 * @param int                  $seconds The window.
	 * @param array<string, mixed> $event   Event row (see row()); its summary is the one for 1.
	 * @param callable(int):string $summary The summary for a count above 1.
	 * @return bool Whether the event was written, folded or inserted.
	 */
	public static function bump( array $columns, int $seconds, array $event, callable $summary ): bool {
		global $wpdb;
		$row   = self::row( $event );
		$where = array( 'ts >= %s' );
		$args  = array( self::table(), gmdate( 'Y-m-d H:i:s', time() - $seconds ) );
		foreach ( array_intersect( array_keys( $row ), $columns ) as $column ) {
			$where[] = '%i = %s';
			array_push( $args, $column, (string) $row[ $column ] );
		}

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10, 2 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the placeholders are built above.
		$newest  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, data FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 1', ...$args ), ARRAY_A );
		$written = 0;
		if ( is_array( $newest ) ) {
			$data          = json_decode( (string) $newest['data'], true );
			$data          = is_array( $data ) ? $data : array();
			$data['count'] = max( 1, (int) ( $data['count'] ?? 1 ) ) + 1;
			$text          = mb_substr( wp_check_invalid_utf8( $summary( $data['count'] ), true ), 0, self::STRING_COLUMNS['summary'], 'UTF-8' );

			$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ts = %s, summary = %s, data = %s WHERE id = %d AND data = %s', self::table(), $row['ts'], $text, (string) wp_json_encode( $data ), (int) $newest['id'], (string) $newest['data'] ) );
		}
		// phpcs:enable
		remove_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10 );
		$wpdb->suppress_errors( $suppressed );

		return 1 === $written || 1 === self::insert_many( array( $event ) );
	}

	/**
	 * Read events, newest first, with `data` decoded. Two queries: the rows and the count.
	 *
	 * @param array<string, mixed> $args Filters and paging: see StoreQuery::rows_sql().
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- StoreQuery prepares them.
		$rows  = $wpdb->get_results( StoreQuery::rows_sql( self::table(), $args ), ARRAY_A );
		$total = $wpdb->get_var( StoreQuery::count_sql( self::table(), $args ) );
		// phpcs:enable

		return array(
			'rows'  => array_map( array( self::class, 'decode' ), is_array( $rows ) ? $rows : array() ),
			'total' => (int) $total,
		);
	}

	/**
	 * The newest events of this site, `data` decoded, in one query: rows only, no count. Null when
	 * the query fails, as when the table is missing; nothing is printed or logged.
	 *
	 * @param int $limit How many, 1 to 100.
	 * @return array<int, array<string, mixed>>|null
	 */
	public static function recent( int $limit ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- StoreQuery prepares it.
		$rows   = $wpdb->get_results( StoreQuery::rows_sql( self::table(), array( 'per_page' => $limit ) ), ARRAY_A );
		$failed = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		if ( $failed || ! is_array( $rows ) ) {
			return null;
		}
		return array_map( array( self::class, 'decode' ), $rows );
	}

	/**
	 * The users who have events on this site, as user ID => their labels, in one query. A user ID
	 * can have more than one label: user 0 is WP-CLI, Cron and System, and a user may be renamed.
	 *
	 * @return array<int, string[]>
	 */
	public static function users(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- StoreQuery prepares it.
		$rows  = $wpdb->get_results( StoreQuery::users_sql( self::table() ), ARRAY_A );
		$users = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$users[ (int) $row['user_id'] ][] = (string) $row['user_label'];
		}
		return $users;
	}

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
		return self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ts < %s ORDER BY ts LIMIT %d', self::table(), $cutoff, $limit ) ) );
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
		$last = self::quietly( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', self::table(), $keep ) ) );
		if ( null === $last || 0 === $last ) {
			return $last;
		}
		return self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d ORDER BY id LIMIT %d', self::table(), $last, $limit ) ) );
	}

	/**
	 * The number of rows and the oldest ts ('' when empty), in one query.
	 *
	 * @return array{rows: int, oldest: string}|null Null on a database error.
	 */
	public static function counts(): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MIN(ts) AS oldest FROM %i', self::table() ), ARRAY_A );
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

	/**
	 * One batch of the rows a user did or that are about them (object `user`), on every site, newest
	 * first, for the eraser. `data` only for `user`/`profile_updated` rows, null for the rest. Null
	 * when the query fails, as when the table is missing; nothing is printed or logged.
	 *
	 * @param int $user_id User.
	 * @param int $limit   Rows at most.
	 * @param int $offset  Rows to skip.
	 * @return array<int, array<string, string|null>>|null
	 */
	public static function user_rows( int $user_id, int $limit, int $offset ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a write-path read.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, user_label, object_type, object_id, summary, ip, ua_short, IF(type = 'user' AND action = 'profile_updated', data, NULL) AS data FROM %i WHERE user_id = %d OR (object_type = 'user' AND object_id = %s) ORDER BY id DESC LIMIT %d OFFSET %d", self::table(), $user_id, (string) $user_id, $limit, $offset ), ARRAY_A );
		$failed = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		return $failed || ! is_array( $rows ) ? null : $rows;
	}

	/**
	 * Set columns of some rows in one UPDATE bound to their IDs. Strings are cut to fit their column.
	 *
	 * @param array<int, array<string, string>> $changes Row ID => column (user_label, summary, ip, ua_short or data) => value.
	 * @return int Rows changed.
	 */
	public static function update_rows( array $changes ): int {
		global $wpdb;
		$sets = array();
		$args = array( self::table() );
		foreach ( array( 'user_label', 'summary', 'ip', 'ua_short', 'data' ) as $column ) {
			$cases = '';
			foreach ( $changes as $id => $values ) {
				if ( isset( $values[ $column ] ) ) {
					$cases .= ' WHEN %d THEN %s';
					$length = self::STRING_COLUMNS[ $column ] ?? null;
					array_push( $args, (int) $id, null === $length ? $values[ $column ] : mb_substr( $values[ $column ], 0, $length, 'UTF-8' ) );
				}
			}
			$sets[] = '' === $cases ? '' : "{$column} = CASE id{$cases} ELSE {$column} END";
		}
		$sets = array_filter( $sets );
		if ( array() === $sets ) {
			return 0;
		}
		$ids = implode( ', ', array_fill( 0, count( $changes ), '%d' ) );
		array_push( $args, ...array_map( 'intval', array_keys( $changes ) ) );
		add_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10, 2 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the placeholders are built above.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id IN (' . $ids . ')', ...$args ) );
		remove_filter( 'pre_get_table_charset', array( self::class, 'table_charset' ), 10 );
		return is_int( $written ) ? $written : 0;
	}

	/**
	 * One event as the column values in INSERT order, each string cut to fit its column.
	 *
	 * @param array<string, mixed> $event Event row.
	 * @return array<string, int|string>
	 */
	private static function row( array $event ): array {
		$row = array();
		foreach ( array( 'ts', 'user_id', 'user_label', 'type', 'action', 'object_type', 'object_id', 'summary', 'data', 'ip', 'ua_short', 'site_id' ) as $column ) {
			$row[ $column ] = $event[ $column ] ?? '';
		}
		$row['ts']      = '' === $row['ts'] ? gmdate( 'Y-m-d H:i:s' ) : $row['ts'];
		$row['user_id'] = max( 0, (int) $row['user_id'] );
		$row['site_id'] = '' === $row['site_id'] ? get_current_blog_id() : max( 1, (int) $row['site_id'] );
		$row['data']    = (string) wp_json_encode( is_array( $row['data'] ) ? $row['data'] : array() );

		foreach ( self::STRING_COLUMNS as $column => $length ) {
			$text           = wp_check_invalid_utf8( is_scalar( $row[ $column ] ) ? (string) $row[ $column ] : '', true );
			$row[ $column ] = mb_substr( $text, 0, $length, 'UTF-8' );
		}
		return $row;
	}

	/**
	 * A row as read: numbers as ints, `data` as an array.
	 *
	 * @param array<string, mixed> $row Row from the table.
	 * @return array<string, mixed>
	 */
	private static function decode( array $row ): array {
		foreach ( array( 'id', 'user_id', 'site_id' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		$data        = is_string( $row['data'] ) ? json_decode( $row['data'], true ) : null;
		$row['data'] = is_array( $data ) ? $data : array();
		return $row;
	}
}
