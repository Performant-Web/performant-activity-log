<?php
/**
 * The daily prune: keep the table inside the retention period and the row cap (F3, Must never 4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * A daily WP-Cron event, `perflog_prune`, on the main site only, prunes the whole network table:
 * rows older than `retention_days`, then the oldest rows beyond `max_rows`, each DELETE bounded to
 * BATCH rows (SPEC §8). A run stops after TIME_LIMIT seconds and, when rows remain, comes back once
 * five minutes later. Each good run stores what it did in `perflog_prune_status` for the log
 * screen's status line; a failed run, or a missing table, writes nothing.
 */
final class Pruner {

	public const HOOK          = 'perflog_prune';
	public const STATUS_OPTION = 'perflog_prune_status';
	public const BATCH         = 500;
	public const TIME_LIMIT    = 20.0;
	public const RETRY_AFTER   = 300;

	/**
	 * Register the cron callback. Adds no query: the event runs only when WP-Cron fires it.
	 */
	public static function hook(): void {
		// Zero arguments: do_action() with none passes '' to the first parameter.
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
	}

	/**
	 * Schedule the daily event on the main site when it is missing. Called on activation and on
	 * admin_init, never on a front-end request; the cron option is autoloaded, so the check is free.
	 */
	public static function schedule(): void {
		if ( is_main_site() && false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK );
		}
	}

	/**
	 * Clear every scheduled run, on deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Prune. Never throws: a failure leaves the last good status in place.
	 *
	 * @param float $seconds How long the run may keep deleting.
	 */
	public static function run( float $seconds = self::TIME_LIMIT ): void {
		try {
			if ( ! Store::exists() ) {
				return;
			}
			self::prune( microtime( true ) + $seconds );
		} catch ( \Throwable $error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the next run tries again.
			unset( $error );
		}
	}

	/**
	 * The status of the last good run, or null before the first.
	 *
	 * @return array{last_run: int, deleted: int, rows: int, oldest: string}|null
	 */
	public static function status(): ?array {
		// From the autoloaded options: get_option() would query for it before the first run.
		$all    = wp_load_alloptions();
		$status = isset( $all[ self::STATUS_OPTION ] ) ? maybe_unserialize( $all[ self::STATUS_OPTION ] ) : null;
		if ( ! is_array( $status ) || ! isset( $status['last_run'], $status['deleted'], $status['rows'], $status['oldest'] ) ) {
			return null;
		}
		return array(
			'last_run' => (int) $status['last_run'],
			'deleted'  => (int) $status['deleted'],
			'rows'     => (int) $status['rows'],
			'oldest'   => (string) $status['oldest'],
		);
	}

	/**
	 * Delete in batches until nothing is left or the deadline passes, then store the status.
	 *
	 * @param float $deadline microtime( true ) to stop at.
	 */
	private static function prune( float $deadline ): void {
		$settings = Settings::all();
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $settings['retention_days'] * DAY_IN_SECONDS );
		$deleted  = 0;
		$full     = self::batches( static fn() => StorePrune::delete_older_than( $cutoff, self::BATCH ), $deadline, $deleted );
		if ( false === $full ) {
			$full = self::batches( static fn() => StorePrune::delete_beyond( $settings['max_rows'], self::BATCH ), $deadline, $deleted );
		}
		if ( null === $full ) {
			return;
		}
		if ( $full ) {
			// Core skips it as a duplicate when a run of the hook is already pending up to ten minutes
			// after this one, overdue ones included (wp_schedule_single_event()).
			wp_schedule_single_event( time() + self::RETRY_AFTER, self::HOOK );
		}
		$counts = StorePrune::counts();
		if ( null === $counts ) {
			return;
		}
		$status = array(
			'last_run' => time(),
			'deleted'  => $deleted,
		);
		update_option( self::STATUS_OPTION, $status + $counts, true );
	}

	/**
	 * Run a bounded DELETE until it removes less than a full batch or the deadline passes.
	 *
	 * @param callable():(int|null) $delete   One bounded DELETE; rows removed, or null on error.
	 * @param float                 $deadline microtime( true ) to stop at.
	 * @param int                   $deleted  Running total, added to.
	 * @return bool|null Whether the last batch was full (rows may remain); null on a database error.
	 */
	private static function batches( callable $delete, float $deadline, int &$deleted ): ?bool {
		do {
			$rows = $delete();
			if ( null === $rows ) {
				return null;
			}
			$deleted += $rows;
		} while ( self::BATCH === $rows && microtime( true ) < $deadline );
		return self::BATCH === $rows;
	}
}
