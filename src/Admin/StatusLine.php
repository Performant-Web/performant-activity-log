<?php
/**
 * The Log tab's status line: the events in the log, the oldest, and the last prune (SPEC §7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Pruner;

/**
 * Builds the status line's text. Each case is one whole translatable sentence: translators cannot
 * reorder joined fragments, and ucfirst() is English-only.
 */
class StatusLine {

	/**
	 * The line for a view. Reads no table: the count and oldest come from the table's own query, and
	 * the last prune from its autoloaded option.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result   The table's query.
	 * @param bool                                                      $filtered Whether a filter is set.
	 */
	public static function text( array $result, bool $filtered ): string {
		$status = Pruner::status();
		return $filtered ? self::filtered( $status ) : self::unfiltered( $result, $status );
	}

	/**
	 * A filtered view says nothing of the log's size, only the prune.
	 *
	 * @param array{last_run: int, deleted: int}|null $status The last prune, or null.
	 */
	private static function filtered( ?array $status ): string {
		if ( null === $status ) {
			return __( 'Not pruned yet', 'performant-activity-log' );
		}
		return sprintf(
			/* translators: 1: how long ago, such as "2 hours", 2: number of events deleted. */
			__( 'Last pruned %1$s ago (deleted %2$s)', 'performant-activity-log' ),
			human_time_diff( $status['last_run'] ),
			number_format_i18n( $status['deleted'] )
		);
	}

	/**
	 * The unfiltered line: the count, the oldest when it is on this page, and the last prune.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result The table's query.
	 * @param array{last_run: int, deleted: int}|null                   $status  The last prune, or null.
	 */
	private static function unfiltered( array $result, ?array $status ): string {
		$total  = $result['total'];
		$count  = number_format_i18n( $total );
		$oldest = self::oldest( $result );
		if ( null === $status ) {
			if ( null === $oldest ) {
				/* translators: %s: number of events, already formatted. */
				return sprintf( _n( '%s event, not pruned yet', '%s events, not pruned yet', $total, 'performant-activity-log' ), $count );
			}
			/* translators: 1: number of events, already formatted, 2: date of the oldest event. */
			return sprintf( _n( '%1$s event, oldest %2$s, not pruned yet', '%1$s events, oldest %2$s, not pruned yet', $total, 'performant-activity-log' ), $count, $oldest );
		}
		$ago     = human_time_diff( $status['last_run'] );
		$deleted = number_format_i18n( $status['deleted'] );
		if ( null === $oldest ) {
			/* translators: 1: number of events, already formatted, 2: how long ago, such as "2 hours", 3: number of events deleted. */
			return sprintf( _n( '%1$s event, last pruned %2$s ago (deleted %3$s)', '%1$s events, last pruned %2$s ago (deleted %3$s)', $total, 'performant-activity-log' ), $count, $ago, $deleted );
		}
		/* translators: 1: number of events, already formatted, 2: date of the oldest event, 3: how long ago, such as "2 hours", 4: number of events deleted. */
		return sprintf( _n( '%1$s event, oldest %2$s, last pruned %3$s ago (deleted %4$s)', '%1$s events, oldest %2$s, last pruned %3$s ago (deleted %4$s)', $total, 'performant-activity-log' ), $count, $oldest, $ago, $deleted );
	}

	/**
	 * The oldest event's date, only when the whole log is on this page: the rows run newest first, so
	 * the last row is the oldest only then.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result The table's query.
	 */
	private static function oldest( array $result ): ?string {
		$last = end( $result['rows'] );
		if ( $result['total'] > LogScreen::PER_PAGE || ! is_array( $last ) || ! is_string( $last['ts'] ?? null ) ) {
			return null;
		}
		return (string) wp_date( 'j F Y', (int) strtotime( $last['ts'] . ' UTC' ) );
	}
}
