<?php
/**
 * The weekly summary email's send: its schedule, the send through wp_mail() and its failure record (F8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * A weekly WP-Cron event, `perflog_weekly_summary`, on the main site only, scheduled when the
 * weekly summary is switched on and cleared when it is switched off. A run sends one plain-text
 * email through the site's own wp_mail() with the week's figures (StoreSummary, SummaryEmail);
 * a week with no events sends nothing. `perflog_summary_last` holds the last attempt, so a
 * duplicated event can never send twice in a week (Must never 3). A failed send records one
 * `system`/`summary_failed` event and is not retried until the next week.
 */
final class WeeklySummary {

	public const HOOK        = 'perflog_weekly_summary';
	public const LAST_OPTION = 'perflog_summary_last';

	/** A run sooner than this after the last attempt does nothing. */
	public const MIN_GAP = 6 * DAY_IN_SECONDS;

	/** The longest failure reason kept. */
	private const REASON_LENGTH = 255;

	/**
	 * Register the cron callback. Adds no query: the event runs only when WP-Cron fires it.
	 */
	public static function hook(): void {
		// Zero arguments: do_action() with none passes '' to the first parameter.
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
	}

	/**
	 * Match the schedule to the switch, on the main site: schedule the weekly event, first run one
	 * week from now, when the summary is on and none is scheduled; clear it when the summary is off.
	 * Called after the settings are saved and on activation.
	 */
	public static function sync(): void {
		$switch = is_multisite() && ! is_main_site();
		if ( $switch ) {
			switch_to_blog( get_main_site_id() );
		}
		try {
			if ( 1 !== Settings::get( 'weekly_summary' ) ) {
				self::unschedule();
			} elseif ( false === wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::HOOK );
			}
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Clear every scheduled run, on deactivation and when the summary is off.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Send the week's summary, at most once in six days. Never throws.
	 */
	public static function run(): void {
		try {
			if ( ! is_main_site() ) {
				return;
			}
			if ( 1 !== Settings::get( 'weekly_summary' ) ) {
				self::unschedule();
				return;
			}
			$now = time();
			if ( $now - (int) get_option( self::LAST_OPTION, 0 ) < self::MIN_GAP ) {
				return;
			}
			update_option( self::LAST_OPTION, $now, false );
			self::send( $now - WEEK_IN_SECONDS, $now );
		} catch ( \Throwable $error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the next week's run tries again.
			unset( $error );
		}
	}

	/**
	 * Build and send the summary for these seconds; record the failure when wp_mail() fails.
	 *
	 * @param int $since First second, UTC timestamp.
	 * @param int $until Last second, UTC timestamp.
	 */
	private static function send( int $since, int $until ): void {
		$week = StoreSummary::week( gmdate( 'Y-m-d H:i:s', $since ), gmdate( 'Y-m-d H:i:s', $until ) );
		if ( null === $week || 0 === $week['total'] ) {
			return;
		}
		$format  = (string) get_option( 'date_format' );
		$from    = (string) wp_date( $format, $since );
		$to      = (string) wp_date( $format, $until );
		$address = Settings::summary_address();
		$subject = SummaryEmail::subject( $week, self::site_name(), $from, $to );
		$body    = SummaryEmail::body( $week, admin_url( 'tools.php?page=perflog' ), $from, $to );

		$reason   = '';
		$listener = static function ( $error ) use ( &$reason ): void {
			$reason = $error instanceof \WP_Error ? $error->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $listener );
		try {
			$sent = wp_mail( $address, $subject, $body );
		} finally {
			remove_action( 'wp_mail_failed', $listener );
		}
		if ( ! $sent ) {
			self::record_failure( $reason, $address );
		}
	}

	/**
	 * Log the failed send once, without the recipient's address.
	 *
	 * @param string $reason  The mailer's message.
	 * @param string $address The recipient.
	 */
	private static function record_failure( string $reason, string $address ): void {
		if ( '' !== $address ) {
			$reason = str_ireplace( $address, '[address]', $reason );
		}
		perflog_record(
			array(
				'type'    => 'system',
				'action'  => 'summary_failed',
				'summary' => __( 'The weekly summary email could not be sent.', 'performant-activity-log' ),
				'data'    => array( 'reason' => mb_substr( $reason, 0, self::REASON_LENGTH ) ),
			)
		);
	}

	/**
	 * The site's name, or on multisite the network's, as plain text for the subject.
	 */
	private static function site_name(): string {
		$network = is_multisite() ? get_network() : null;
		$name    = $network ? $network->site_name : (string) get_option( 'blogname' );
		return wp_specialchars_decode( $name, ENT_QUOTES );
	}
}
