<?php
/**
 * Tools → Activity Log → Statistics: events per day, by type, the most active users, failed logins (F17).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\StoreStats;

/**
 * The Statistics tab of the log screen, which LogScreen prints. Server-rendered: the window is a
 * plain link, the charts are inline SVG (StatsChart) and no script is needed. The figures come from
 * StoreStats, three queries at most (SPEC §8).
 */
final class StatsScreen {

	public const TAB = 'stats';

	/**
	 * The tab's URL.
	 */
	public static function url(): string {
		return add_query_arg( 'tab', self::TAB, LogFilters::url() );
	}

	/**
	 * Whether the current request asks for this tab.
	 */
	public static function is_current(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the tab.
		return isset( $_GET['tab'] ) && self::TAB === $_GET['tab'];
	}

	/**
	 * The window asked for: 7, 30 or 90 days; anything else reads as 30.
	 */
	public static function days(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the window.
		$days = isset( $_GET['days'] ) ? absint( wp_unslash( $_GET['days'] ) ) : 30;
		return in_array( $days, StoreStats::WINDOWS, true ) ? $days : 30;
	}

	/**
	 * Print the tab.
	 */
	public function render(): void {
		if ( ! current_user_can( LogScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		$days = self::days();
		$this->render_windows( $days );
		$stats = StoreStats::window( $days );
		if ( null === $stats ) {
			printf(
				'<div class="notice notice-error inline"><p>%s %s</p></div>',
				esc_html__( 'The statistics could not be read.', 'performant-activity-log' ),
				wp_kses_post( LogScreen::help_link() )
			);
			return;
		}
		$used = count( $stats['days'] );
		if ( $used < $days ) {
			/* translators: 1: days shown, 2: days the log keeps. */
			$heading = sprintf( _n( 'Last %1$d day (the log keeps %2$d days).', 'Last %1$d days (the log keeps %2$d days).', $used, 'performant-activity-log' ), $used, $used );
		} else {
			/* translators: %d: days. */
			$heading = sprintf( _n( 'Last %d day', 'Last %d days', $used, 'performant-activity-log' ), $used );
		}
		printf( '<h2>%s</h2>', esc_html( $heading ) );
		if ( 0 === $stats['total'] ) {
			/* translators: %d: days. */
			printf( '<p>%s</p>', esc_html( sprintf( _n( 'No events in the last %d day.', 'No events in the last %d days.', $used, 'performant-activity-log' ), $used ) ) );
			return;
		}
		echo '<div class="perflog-stats">';
		// StatsChart escapes every part.
		echo StatsChart::per_day( $stats['days'], $stats['per_day'], $stats['per_type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo StatsChart::by_type( $stats['per_type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo StatsChart::users( $stats['users'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo StatsChart::failed_logins( $stats['failed_logins'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/**
	 * Print the three window links.
	 *
	 * @param int $current The window shown.
	 */
	private function render_windows( int $current ): void {
		$labels = array(
			7  => __( 'Last 7 days', 'performant-activity-log' ),
			30 => __( 'Last 30 days', 'performant-activity-log' ),
			90 => __( 'Last 90 days', 'performant-activity-log' ),
		);
		echo '<p class="perflog-windows">';
		foreach ( $labels as $days => $label ) {
			printf(
				'<a class="button%s" href="%s"%s>%s</a> ',
				$days === $current ? ' button-primary' : '',
				esc_url( add_query_arg( 'days', $days, self::url() ) ),
				$days === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</p>';
	}
}
