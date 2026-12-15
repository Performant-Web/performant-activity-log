<?php
/**
 * The Dashboard's "Recent activity" widget, off by default (F2).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

/**
 * Lists this site's five newest events (when, who, what) with a link to the full log, in one query.
 * Registered only when the `dashboard_widget` setting is on and the user has the log's view
 * capability; off, it reads the setting alone (autoloaded on a single site) and runs no query.
 * Screen Options can still hide it per user. When the table is missing it says so and links to
 * Tools → Activity Log, where Repair is; no notice anywhere else.
 */
final class DashboardWidget {

	public const ID    = 'perflog_recent_activity';
	public const LIMIT = 5;

	/**
	 * Register the WordPress hooks.
	 */
	public function hook(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'register' ) );
	}

	/**
	 * Add the widget when it is switched on and the user may see the log.
	 */
	public function register(): void {
		if ( ! self::switched_on() || ! current_user_can( LogScreen::capability() ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'Recent activity', 'performant-activity-log' ), array( $this, 'render' ) );
	}

	/**
	 * Whether the setting is on. On a single site, settings never saved are not among the autoloaded
	 * options (Settings::update() always autoloads), and get_option() would spend a query finding
	 * that out: off, with no query (SPEC §8).
	 */
	private static function switched_on(): bool {
		if ( ! is_multisite() && ! array_key_exists( Settings::OPTION, wp_load_alloptions() ) ) {
			return false;
		}
		return 1 === Settings::get( 'dashboard_widget' );
	}

	/**
	 * Print the widget.
	 */
	public function render(): void {
		$rows = Store::recent( self::LIMIT );
		if ( null === $rows ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'The log table is missing.', 'performant-activity-log' ),
				esc_url( LogFilters::url() ),
				esc_html__( 'Repair it in Tools → Activity Log.', 'performant-activity-log' )
			);
			return;
		}
		if ( array() === $rows ) {
			printf( '<p>%s</p>', esc_html__( 'Nothing logged yet. Events appear here as people change things on your site.', 'performant-activity-log' ) );
		} else {
			echo '<ul class="perflog-recent">';
			foreach ( $rows as $row ) {
				self::row( $row );
			}
			echo '</ul>';
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( LogFilters::url() ), esc_html__( 'View the full log', 'performant-activity-log' ) );
	}

	/**
	 * Print one event: how long ago, who, what.
	 *
	 * @param array<string, mixed> $row Event from Store::recent().
	 */
	private static function row( array $row ): void {
		$time  = (int) strtotime( (string) $row['ts'] . ' UTC' );
		$label = '' !== (string) $row['user_label']
			? (string) $row['user_label']
			/* translators: %d: user ID. */
			: sprintf( __( 'User %d', 'performant-activity-log' ), (int) $row['user_id'] );
		/* translators: %s: a time span, such as "5 mins". */
		$ago = sprintf( __( '%s ago', 'performant-activity-log' ), human_time_diff( $time ) );
		printf(
			'<li><time datetime="%1$s" title="%2$s">%3$s</time>, %4$s: %5$s</li>',
			esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $time ) ),
			esc_attr( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ),
			esc_html( $ago ),
			esc_html( $label ),
			esc_html( (string) $row['summary'] )
		);
	}
}
