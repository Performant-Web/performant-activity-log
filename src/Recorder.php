<?php
/**
 * Takes events, completes and masks them, holds them in memory, and writes them once at shutdown.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * The only way into the log (SPEC §5.2, F6). A request that records nothing does nothing: the
 * shutdown callback is registered by the first buffered event. Every public entry point catches
 * every \Throwable, so a logging failure never breaks the site.
 */
final class Recorder {

	/** The stable event types (F6). Other plugins may use their own. */
	public const TYPES = array( 'auth', 'content', 'media', 'comment', 'user', 'plugin', 'theme', 'core', 'setting', 'woocommerce', 'network', 'system' );

	/** Events kept per request; later ones are counted in one overflow event. */
	public const MAX_EVENTS = 100;

	/**
	 * Setting names that are churn or our own writes (Must never 5): exact names, prefixes, then
	 * suffixes (locks, timestamps, schema versions). WooCommerce's own background writes are churn
	 * too (#27), and so is core's `recently_activated`: the Plugins screen's own list, written by
	 * deactivate_plugins() and pruned on plugins.php loads; the `plugin` events already say what
	 * happened (#116). Action Scheduler (bundled with WooCommerce) adds `as_has_wp_comment_logs` in
	 * ActionScheduler_WPCommentCleaner::has_logs() on a fresh site's first admin visit, found by
	 * tests/e2e/org/no-churn.spec.ts (#105). Always applied; the Settings tab shows them under the
	 * user's own list (#49).
	 */
	public const IGNORED_SETTINGS         = array( 'cron', 'rewrite_rules', 'woocommerce_marketplace_suggestions', 'recently_activated', 'as_has_wp_comment_logs' );
	public const IGNORED_SETTING_PREFIXES = array( '_transient_', '_site_transient_', 'perflog_', 'action_scheduler_', 'woocommerce_admin_', 'wc_admin_', 'wc_remote_inbox_', 'woocommerce_tracker_' );
	public const IGNORED_SETTING_SUFFIXES = array( '_lock', '_last_run', '_version' );

	/** The last failed write on this site, shown on its log screen until dismissed: ts (UTC), dropped, message. Not autoloaded. */
	public const WRITE_ERROR_OPTION = 'perflog_write_error';

	/** What type and action must look like (also what `wp performant-log list --type` accepts). */
	public const SLUG = '/^[a-z0-9_-]{1,40}$/';

	/**
	 * Completed, masked events waiting for shutdown.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $buffer = array();

	/**
	 * Events past the cap in this request.
	 *
	 * @var int
	 */
	private static int $overflow = 0;

	/**
	 * Events to fold into a recent matching row at shutdown, each with its window and summary.
	 *
	 * @var array<int, array{event: array<string, mixed>, seconds: int, summary: callable(int): string}>
	 */
	private static array $collapsed = array();

	/** The columns a collapsed event must share with the row it is folded into. */
	private const COLLAPSE_MATCH = array( 'type', 'action', 'ip', 'object_id', 'site_id' );

	/**
	 * Record an event. Invalid events are dropped; nothing here touches the database.
	 *
	 * @param array<string, mixed> $event type, action, summary; optionally object_type, object_id, data, user_id, user_label.
	 */
	public static function record( array $event ): void {
		try {
			$event = self::accept( $event );
			if ( null !== $event ) {
				self::$buffer[] = $event;
			}
		} catch ( \Throwable $error ) {
			self::report( $error );
		}
	}

	/**
	 * Record an event that is folded into the newest row with the same type, action, IP and object
	 * from the last $seconds, adding 1 to its data.count (SPEC §7: failed logins). Costs two queries
	 * at shutdown instead of a share of the one INSERT.
	 *
	 * @param array<string, mixed> $event   As for record(); its summary is the one for a count of 1.
	 * @param int                  $seconds The window.
	 * @param callable(int):string $summary The summary for a count above 1.
	 */
	public static function collapse( array $event, int $seconds, callable $summary ): void {
		try {
			$event = self::accept( $event );
			if ( null !== $event ) {
				$event['data']['count'] = 1;
				self::$collapsed[]      = array(
					'event'   => $event,
					'seconds' => $seconds,
					'summary' => $summary,
				);
			}
		} catch ( \Throwable $error ) {
			self::report( $error );
		}
	}

	/**
	 * Write the buffer in one query. Hooked on shutdown by the first buffered event. Events the
	 * database refused are noted for the log screen (note_failure()).
	 */
	public static function flush(): void {
		// Each buffered event, each collapsed event (one bump each) and the one overflow event.
		$pending = count( self::$buffer ) + count( self::$collapsed ) + ( self::$overflow > 0 ? 1 : 0 );
		$reason  = '';
		try {
			$events = self::$buffer;
			if ( self::$overflow > 0 ) {
				$events[] = self::overflow_event( self::$overflow );
			}
			$collapsed       = self::$collapsed;
			self::$buffer    = array();
			self::$overflow  = 0;
			self::$collapsed = array();
			remove_action( 'shutdown', array( self::class, 'flush' ) );
			// The "IP addresses" setting applies to new events only; rows in the log keep theirs.
			$setting  = self::ip_setting( array_merge( $events, array_column( $collapsed, 'event' ) ) );
			$where    = static fn ( array $event ): array => array_replace( $event, array( 'ip' => IpAddress::stored( (string) $event['ip'], $setting ) ) );
			$pending -= Store::insert_many( array_map( $where, $events ) );
			foreach ( $collapsed as $item ) {
				$pending -= Store::bump( self::COLLAPSE_MATCH, $item['seconds'], $where( $item['event'] ), $item['summary'] ) ? 1 : 0;
			}
			$reason = Store::write_error();
		} catch ( \Throwable $error ) {
			self::report( $error );
			$reason = $error->getMessage();
		}
		self::note_failure( $pending, $reason );
	}

	/**
	 * The default ignore rule, hooked on perflog_ignore early so later filters can overrule it: a
	 * setting change (a `setting` event, or a WooCommerce settings tab's) whose option is churn or on
	 * the Settings tab's ignored list.
	 *
	 * @param mixed                $ignore Whether to drop the event so far.
	 * @param array<string, mixed> $event  The completed event.
	 * @return bool
	 */
	public static function ignore_by_default( $ignore, array $event ): bool {
		$type = $event['type'] ?? '';
		if ( $ignore || ! ( 'setting' === $type || ( 'woocommerce' === $type && 'settings_changed' === ( $event['action'] ?? '' ) ) ) ) {
			return (bool) $ignore;
		}
		$name = (string) ( $event['object_id'] ?? '' );
		return self::is_churn( $name ) || Settings::ignores_option( $name );
	}

	/**
	 * Whether an option name is churn or our own write, by the built-in rule alone.
	 *
	 * @param string $name An option name.
	 */
	public static function is_churn( string $name ): bool {
		return in_array( $name, self::IGNORED_SETTINGS, true )
			|| array() !== array_filter( self::IGNORED_SETTING_PREFIXES, fn( $prefix ) => str_starts_with( $name, $prefix ) )
			|| array() !== array_filter( self::IGNORED_SETTING_SUFFIXES, fn( $suffix ) => str_ends_with( $name, $suffix ) );
	}

	/**
	 * Who did it, as shown in the log, when the event names no one.
	 *
	 * @param int  $user_id The acting user, or 0.
	 * @param bool $cli     Whether this is a WP-CLI run.
	 * @param bool $cron    Whether this is a cron run.
	 * @return string
	 */
	public static function user_label( int $user_id, bool $cli, bool $cron ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( $user ) {
			return '' !== $user->display_name ? $user->display_name : $user->user_login;
		}
		if ( $cli ) {
			return 'WP-CLI';
		}
		return $cron ? 'Cron' : 'System';
	}

	/**
	 * Validate, complete, mask and filter one event, and make room for it.
	 *
	 * @param array<string, mixed> $event The event as given.
	 * @return array<string, mixed>|null The completed event to hold, or null when it is dropped.
	 */
	private static function accept( array $event ): ?array {
		if ( ! self::is_valid( $event ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				_doing_it_wrong( 'perflog_record', esc_html__( 'An event needs a type, an action and a summary. The type and the action are 1 to 40 characters of a-z, 0-9, _ and -; data, when given, is an array.', 'performant-activity-log' ), '0.1.0' );
			}
			return null;
		}

		$event = self::complete( $event );

		/**
		 * Whether to drop an event before it is buffered.
		 *
		 * @param bool                 $ignore False, or true from an earlier filter (the default ignore list).
		 * @param array<string, mixed> $event  The completed event, data already masked.
		 */
		if ( apply_filters( 'perflog_ignore', false, $event ) ) {
			return null;
		}

		if ( count( self::$buffer ) + count( self::$collapsed ) >= self::MAX_EVENTS && ! self::make_room( $event ) ) {
			++self::$overflow;
			return null;
		}
		if ( ! has_action( 'shutdown', array( self::class, 'flush' ) ) ) {
			add_action( 'shutdown', array( self::class, 'flush' ) );
		}
		return $event;
	}

	/**
	 * On a full buffer, drop the newest `setting` event into the overflow so a non-setting event
	 * fits (#115): another plugin's option churn must not push its own activation out of the log
	 * (SPEC §3 P4). Collapsed events and WooCommerce settings changes never give way.
	 *
	 * @param array<string, mixed> $event The completed event that wants a place.
	 * @return bool Whether a place was made.
	 */
	private static function make_room( array $event ): bool {
		if ( 'setting' === $event['type'] ) {
			return false;
		}
		for ( $i = count( self::$buffer ) - 1; $i >= 0; $i-- ) {
			if ( 'setting' === self::$buffer[ $i ]['type'] ) {
				array_splice( self::$buffer, $i, 1 );
				++self::$overflow;
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the event has what the log needs.
	 *
	 * @param array<string, mixed> $event The event as given.
	 * @return bool
	 */
	private static function is_valid( array $event ): bool {
		foreach ( array( 'type', 'action' ) as $key ) {
			if ( ! is_string( $event[ $key ] ?? null ) || 1 !== preg_match( self::SLUG, $event[ $key ] ) ) {
				return false;
			}
		}
		return is_string( $event['summary'] ?? null ) && '' !== trim( $event['summary'] )
			&& is_array( $event['data'] ?? array() );
	}

	/**
	 * The event with when, who and where filled in, and its data masked.
	 *
	 * @param array<string, mixed> $event A valid event.
	 * @return array<string, mixed> A row for Store::insert_many().
	 */
	private static function complete( array $event ): array {
		$cli     = defined( 'WP_CLI' ) && WP_CLI;
		$cron    = wp_doing_cron();
		$user_id = isset( $event['user_id'] ) ? max( 0, (int) $event['user_id'] ) : get_current_user_id();
		$label   = $event['user_label'] ?? '';

		return array(
			'ts'          => gmdate( 'Y-m-d H:i:s' ),
			'user_id'     => $user_id,
			'user_label'  => is_string( $label ) && '' !== $label ? $label : self::user_label( $user_id, $cli, $cron ),
			'type'        => $event['type'],
			'action'      => $event['action'],
			'object_type' => is_scalar( $event['object_type'] ?? null ) ? (string) $event['object_type'] : '',
			'object_id'   => is_scalar( $event['object_id'] ?? null ) ? (string) $event['object_id'] : '',
			'summary'     => trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $event['summary'] ) ) ),
			'data'        => Masker::mask_array( $event['data'] ?? array() ),
			// No "where" for WP-CLI and cron: the address and the user agent are the server's own.
			'ip'          => $cli || $cron ? '' : self::ip(),
			'ua_short'    => $cli || $cron ? '' : self::ua_short(),
			'site_id'     => get_current_blog_id(),
		);
	}

	/**
	 * The client's address: REMOTE_ADDR only. Forwarded headers are set by the client and can lie.
	 *
	 * @return string
	 */
	private static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';

		/**
		 * The IP address stored with an event. A site behind a trusted proxy can supply the real one.
		 *
		 * @param string $ip REMOTE_ADDR, or '' when it is not an IP address.
		 */
		$ip = apply_filters( 'perflog_ip', $ip );
		// A filter may return anything: keep only an address.
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? (string) $ip : '';
	}

	/**
	 * The "IP addresses" setting, read only when an event holds an address: at shutdown, so a page
	 * load does no more than buffer (SPEC §5.2). Free on a single site (autoloaded, or never saved);
	 * on multisite one `sitemeta` read of the network settings, cached for the request.
	 *
	 * @param array<int, array<string, mixed>> $events The events to write.
	 */
	private static function ip_setting( array $events ): int {
		foreach ( $events as $event ) {
			if ( '' !== ( $event['ip'] ?? '' ) ) {
				return Settings::get_cheaply( 'ip_addresses' );
			}
		}
		return Settings::IP_FULL;
	}

	/**
	 * The browser and system families, never the full user agent.
	 *
	 * @return string
	 */
	private static function ua_short(): string {
		return UserAgent::summarise( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' );
	}

	/**
	 * The event that says how many events past the cap were not recorded.
	 *
	 * @param int $count Events past the cap.
	 * @return array<string, mixed>
	 */
	private static function overflow_event( int $count ): array {
		return self::complete(
			array(
				'type'    => 'system',
				'action'  => 'overflow',
				/* translators: %d: number of events. */
				'summary' => sprintf( _n( '%d more event in this request was not recorded.', '%d more events in this request were not recorded.', $count, 'performant-activity-log' ), $count ),
				'data'    => array( 'not_recorded' => $count ),
			)
		);
	}

	/**
	 * Keep events the database refused for the log screen (SPEC §3 P4): one option write, summing the
	 * count, and only after a failure. When the table is missing, nothing: Repair shows that (SPEC §7).
	 *
	 * @param int    $dropped Events not written by this flush.
	 * @param string $reason  The database's error or the exception's message.
	 */
	private static function note_failure( int $dropped, string $reason ): void {
		if ( $dropped < 1 ) {
			return;
		}
		try {
			if ( ! Store::exists() ) {
				return;
			}
			$previous = get_option( self::WRITE_ERROR_OPTION );
			$before   = is_array( $previous ) ? max( 0, (int) ( $previous['dropped'] ?? 0 ) ) : 0;
			$message  = Masker::mask_value( 'message', wp_check_invalid_utf8( $reason, true ) );
			update_option(
				self::WRITE_ERROR_OPTION,
				array(
					'ts'      => gmdate( 'Y-m-d H:i:s' ),
					'dropped' => $before + $dropped,
					'message' => mb_substr( is_string( $message ) ? $message : Masker::MASK, 0, 255, 'UTF-8' ),
				),
				false
			);
		} catch ( \Throwable $error ) {
			self::report( $error );
		}
	}

	/**
	 * Note a failure in the PHP error log, only when debugging. A failed write is also kept by note_failure().
	 *
	 * @param \Throwable $error The failure.
	 */
	private static function report( \Throwable $error ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debugging only, by design (P1: never break the site).
			error_log( 'Performant Activity Log: an event was not recorded: ' . $error->getMessage() );
		}
	}
}
