<?php
/**
 * Fills in an event's when, who and where, masks its data, and makes the event that counts the overflow.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Turns a validated event into the row Store writes. Called by Recorder on every event and by
 * Recorder::flush() for the overflow event. Nothing here touches the database.
 */
final class EventCompleter {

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
	 * The event with when, who and where filled in, and its data masked. An event with
	 * `'where' => false` keeps no IP address and no browser: Listeners\PrivacyRequests sets it for a
	 * confirmation through the emailed link, where both are the requester's (SPEC F12). It is not
	 * part of the public perflog_record() contract.
	 *
	 * @param array<string, mixed> $event A valid event.
	 * @return array<string, mixed> A row for Store::insert_many().
	 */
	public static function complete( array $event ): array {
		$cli     = defined( 'WP_CLI' ) && WP_CLI;
		$cron    = wp_doing_cron();
		$user_id = isset( $event['user_id'] ) ? max( 0, (int) $event['user_id'] ) : get_current_user_id();
		$label   = $event['user_label'] ?? '';
		// No "where" for WP-CLI and cron: the address and the user agent are the server's own.
		$where = ! $cli && ! $cron && false !== ( $event['where'] ?? true );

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
			'ip'          => $where ? self::ip() : '',
			'ua_short'    => $where ? self::ua_short() : '',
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
	public static function ip_setting( array $events ): int {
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
	public static function overflow_event( int $count ): array {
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
}
