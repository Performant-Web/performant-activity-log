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

	/** Setting names that are churn or our own writes (Must never 5): exact, then prefixes. */
	private const IGNORED_SETTINGS       = array( 'cron', 'rewrite_rules' );
	private const IGNORED_SETTING_PREFIX = '/^(?:_transient_|_site_transient_|perflog_|action_scheduler_)/';

	/** What type and action must look like. */
	private const SLUG = '/^[a-z0-9_-]{1,40}$/';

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
	 * Record an event. Invalid events are dropped; nothing here touches the database.
	 *
	 * @param array<string, mixed> $event type, action, summary; optionally object_type, object_id, data, user_id, user_label.
	 */
	public static function record( array $event ): void {
		try {
			self::buffer( $event );
		} catch ( \Throwable $error ) {
			self::report( $error );
		}
	}

	/**
	 * Write the buffer in one query. Hooked on shutdown by the first buffered event.
	 */
	public static function flush(): void {
		try {
			$events = self::$buffer;
			if ( self::$overflow > 0 ) {
				$events[] = self::overflow_event( self::$overflow );
			}
			self::$buffer   = array();
			self::$overflow = 0;
			remove_action( 'shutdown', array( self::class, 'flush' ) );
			Store::insert_many( $events );
		} catch ( \Throwable $error ) {
			self::report( $error );
		}
	}

	/**
	 * The default ignore rule, hooked on perflog_ignore early so later filters can overrule it.
	 *
	 * @param mixed                $ignore Whether to drop the event so far.
	 * @param array<string, mixed> $event  The completed event.
	 * @return bool
	 */
	public static function ignore_by_default( $ignore, array $event ): bool {
		if ( $ignore || 'setting' !== ( $event['type'] ?? '' ) ) {
			return (bool) $ignore;
		}
		$name = (string) ( $event['object_id'] ?? '' );
		return in_array( $name, self::IGNORED_SETTINGS, true ) || 1 === preg_match( self::IGNORED_SETTING_PREFIX, $name );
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
	 * Validate, complete, mask, filter and hold one event.
	 *
	 * @param array<string, mixed> $event The event as given.
	 */
	private static function buffer( array $event ): void {
		if ( ! self::is_valid( $event ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				_doing_it_wrong( 'perflog_record', esc_html__( 'An event needs a type, an action and a summary. The type and the action are 1 to 40 characters of a-z, 0-9, _ and -; data, when given, is an array.', 'performant-activity-log' ), '0.1.0' );
			}
			return;
		}

		$event = self::complete( $event );

		/**
		 * Whether to drop an event before it is buffered.
		 *
		 * @param bool                 $ignore False, or true from an earlier filter (the default ignore list).
		 * @param array<string, mixed> $event  The completed event, data already masked.
		 */
		if ( apply_filters( 'perflog_ignore', false, $event ) ) {
			return;
		}

		if ( count( self::$buffer ) >= self::MAX_EVENTS ) {
			++self::$overflow;
			return;
		}
		if ( array() === self::$buffer ) {
			add_action( 'shutdown', array( self::class, 'flush' ) );
		}
		self::$buffer[] = $event;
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
	 * Note a failure in the PHP error log, only when debugging. Never shown, never stored.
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
