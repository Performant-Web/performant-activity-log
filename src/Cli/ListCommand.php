<?php
/**
 * `wp performant-log list`: the log's events in a terminal.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Cli;

use Performant\ActivityLog\Admin\RoleFilter;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

/**
 * Reads the current site's events through Store::query() only, and prints them with WP-CLI's
 * formatter (SPEC §6 F5). Registered from Plugin::boot() only under WP-CLI. It only reads, so it
 * records nothing. No capability check: WP-CLI runs as the server user.
 */
final class ListCommand {

	/** The columns printed, in order. */
	public const COLUMNS = array( 'id', 'ts', 'user', 'type', 'action', 'object_type', 'object_id', 'summary', 'ip' );

	/** Store::query()'s largest page (StoreQuery::rows_sql()). */
	private const PAGE = 100;

	/**
	 * Add the command to WP-CLI.
	 */
	public static function register(): void {
		\WP_CLI::add_command( 'performant-log list', self::class );
	}

	/**
	 * Lists the activity log's events for this site, newest first.
	 *
	 * WP-CLI's global --user=<id|login|email> also filters: only that user's events are listed.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only events of this type, such as auth, content or setting.
	 *
	 * [--since=<date>]
	 * : Only events at or after this date, in the site's timezone: "2026-12-01", "-7 days".
	 *
	 * [--role=<role>]
	 * : Only events by users who hold this role on this site, such as administrator.
	 *
	 * [--ip=<address>]
	 * : Only events from this IP address, exactly as stored.
	 *
	 * [--limit=<n>]
	 * : At most this many events; 0 for all.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-log list --type=auth --since="-7 days"
	 *     wp performant-log list --user=admin --format=csv
	 *     wp performant-log list --role=administrator --ip=203.0.113.5
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$filters = self::filters( $assoc_args );
		$limit   = self::limit( (string) ( $assoc_args['limit'] ?? '100' ) );
		if ( ! Store::exists() ) {
			\WP_CLI::error( 'The log table is missing. Open Tools → Activity Log and click Repair.' );
		}

		\WP_CLI\Utils\format_items(
			(string) ( $assoc_args['format'] ?? 'table' ),
			array_map( array( self::class, 'item' ), self::read( $filters, $limit ) ),
			self::COLUMNS
		);
	}

	/**
	 * Store::query() filters from the options; exits 1 for one that can't be used.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return array<string, mixed>
	 */
	private static function filters( array $assoc_args ): array {
		$filters = array();
		// --user is WP-CLI's global option: WP-CLI checks it and never passes it on. Only the command
		// line's value counts, not a `user:` default from wp-cli.yml.
		$user = \WP_CLI::get_runner()->runtime_config['user'] ?? null;
		if ( is_scalar( $user ) && '' !== (string) $user ) {
			$filters['user_id'] = self::user_id( (string) $user );
		}
		if ( isset( $assoc_args['type'] ) ) {
			$type = (string) $assoc_args['type'];
			if ( 1 !== preg_match( Recorder::SLUG, $type ) ) {
				\WP_CLI::error( "Invalid --type={$type}: use 1 to 40 characters of a-z, 0-9, _ and -." );
			}
			$filters['type'] = $type;
		}
		if ( isset( $assoc_args['since'] ) ) {
			$filters['since'] = self::since( (string) $assoc_args['since'] );
		}
		if ( isset( $assoc_args['role'] ) ) {
			$filters['user_ids'] = self::role_user_ids( (string) $assoc_args['role'] );
		}
		if ( isset( $assoc_args['ip'] ) ) {
			$filters['ip'] = self::ip( (string) $assoc_args['ip'] );
		}
		return $filters;
	}

	/**
	 * The IDs of the users on this site who hold a role, for Store::query()'s user_ids.
	 *
	 * @param string $role Role slug.
	 * @return int[]
	 *
	 * Exits 1 for a role that does not exist; warns when the lookup stopped at its cap.
	 */
	private static function role_user_ids( string $role ): array {
		$ids = RoleFilter::user_ids( $role );
		if ( null === $ids ) {
			\WP_CLI::error( "Unknown --role={$role}." );
		}
		if ( RoleFilter::truncated( $ids ) ) {
			\WP_CLI::warning( 'Showing events by the first 1,000 users with this role.' );
		}
		return $ids;
	}

	/**
	 * The IP address as stored; exits 1 when it is not an IPv4 or IPv6 address.
	 *
	 * @param string $ip The option's value.
	 */
	private static function ip( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			\WP_CLI::error( "Invalid --ip={$ip}: use an IPv4 or IPv6 address, as stored." );
		}
		return $ip;
	}

	/**
	 * The ID of the user an ID, login or email names.
	 *
	 * @param string $user ID, login or email.
	 *
	 * Exits 1 when no user matches.
	 */
	private static function user_id( string $user ): int {
		if ( ctype_digit( $user ) ) {
			$found = get_user_by( 'id', (int) $user );
		} else {
			$found = get_user_by( is_email( $user ) ? 'email' : 'login', $user );
		}
		if ( ! $found ) {
			\WP_CLI::error( "No user matches --user={$user}." );
		}
		return $found->ID;
	}

	/**
	 * A date read in the site's timezone, as UTC `Y-m-d H:i:s`.
	 *
	 * @param string $since Any date strtotime() reads.
	 *
	 * Exits 1 when it is not a date.
	 */
	private static function since( string $since ): string {
		// date_create() parses as strtotime() does, but relative to the site's timezone, not PHP's.
		$date = '' === trim( $since ) ? false : date_create( $since, wp_timezone() );
		if ( false === $date ) {
			\WP_CLI::error( "Invalid --since={$since}: use a date such as 2026-12-01 or \"-7 days\"." );
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The limit, a whole number of 0 or more; 0 means no limit.
	 *
	 * @param string $limit The option's value.
	 *
	 * Exits 1 when it is not a whole number of 0 or more.
	 */
	private static function limit( string $limit ): int {
		if ( 1 !== preg_match( '/^\d+$/', $limit ) ) {
			\WP_CLI::error( "Invalid --limit={$limit}: use a whole number of 0 or more (0 for all)." );
		}
		return (int) $limit;
	}

	/**
	 * The rows, newest first, a page at a time up to the limit.
	 *
	 * @param array<string, mixed> $filters Store::query() filters.
	 * @param int                  $limit   At most this many; 0 for all.
	 * @return array<int, array<string, mixed>>
	 */
	private static function read( array $filters, int $limit ): array {
		$rows = array();
		$page = 1;
		do {
			$args  = array_merge(
				$filters,
				array(
					'per_page' => self::PAGE,
					'page'     => $page++,
				)
			);
			$batch = Store::query( $args )['rows'];
			array_push( $rows, ...$batch );
			$more = self::PAGE === count( $batch ) && ( 0 === $limit || count( $rows ) < $limit );
		} while ( $more );
		return 0 === $limit ? $rows : array_slice( $rows, 0, $limit );
	}

	/**
	 * One row as printed.
	 *
	 * @param array<string, mixed> $row Row from Store::query().
	 * @return array<string, mixed>
	 */
	private static function item( array $row ): array {
		$item = array();
		foreach ( self::COLUMNS as $column ) {
			$item[ $column ] = 'user' === $column ? $row['user_label'] : $row[ $column ];
		}
		return $item;
	}
}
