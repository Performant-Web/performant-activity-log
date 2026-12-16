<?php
/**
 * Keeps the last failed write for the log screen, when the database refused events (SPEC §7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Called by Recorder::flush() after a write fails. One option write, summing the count, and only
 * after a failure. Never breaks the site: every throwable is caught.
 */
final class WriteError {

	/** The last failed write on this site, shown on its log screen until dismissed: ts (UTC), dropped, message. Not autoloaded. */
	public const OPTION = 'perflog_write_error';

	/**
	 * Keep events the database refused for the log screen (SPEC §3 P4): one option write, summing the
	 * count, and only after a failure. When the table is missing, nothing: Repair shows that (SPEC §7).
	 *
	 * @param int    $dropped Events not written by this flush.
	 * @param string $reason  The database's error or the exception's message.
	 */
	public static function note( int $dropped, string $reason ): void {
		if ( $dropped < 1 ) {
			return;
		}
		try {
			if ( ! Store::exists() ) {
				return;
			}
			$previous = get_option( self::OPTION );
			$before   = is_array( $previous ) ? max( 0, (int) ( $previous['dropped'] ?? 0 ) ) : 0;
			$message  = Masker::mask_value( 'message', wp_check_invalid_utf8( $reason, true ) );
			update_option(
				self::OPTION,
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
	 * Note a failure in the PHP error log, only when debugging. The failed write is also kept by note().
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
