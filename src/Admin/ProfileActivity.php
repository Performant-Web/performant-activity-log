<?php
/**
 * "My activity" on the user's own profile (F4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Store;

/**
 * Lists the current user's 20 newest events on this site on their own Profile screen, in two
 * queries (the rows and the count), whatever their role (SPEC §10: only their own rows). Hooked on
 * `show_user_profile` only: WordPress fires `edit_user_profile` for someone else's profile, where
 * administrators use the log screen's User filter instead. A failed login on the account is listed
 * without its IP address and browser: those are whoever made the attempt's.
 */
final class ProfileActivity {

	public const LIMIT = 20;

	/**
	 * Register the WordPress hooks.
	 */
	public function hook(): void {
		add_action( 'show_user_profile', array( $this, 'render' ) );
	}

	/**
	 * Print the section, only on the current user's own profile.
	 *
	 * @param mixed $user The profile's user, as WordPress passes it.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || get_current_user_id() !== $user->ID || 0 === $user->ID ) {
			return;
		}
		printf( '<h2 id="perflog-my-activity">%s</h2>', esc_html__( 'My activity', 'performant-activity-log' ) );

		$result = self::read( $user->ID );
		if ( null === $result ) {
			printf( '<p>%s</p>', esc_html__( "Your activity can't be shown right now.", 'performant-activity-log' ) );
			return;
		}
		if ( array() === $result['rows'] ) {
			printf( '<p>%s</p>', esc_html__( 'No activity recorded for your account yet.', 'performant-activity-log' ) );
			return;
		}
		self::table( $result['rows'] );
		self::footer( $user->ID, count( $result['rows'] ), $result['total'] );
	}

	/**
	 * The user's newest rows and their count, or null when the query fails (the table is missing).
	 * Errors are suppressed so a missing table prints and logs nothing.
	 *
	 * @param int $user_id User.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}|null
	 */
	private static function read( int $user_id ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = Store::query(
			array(
				'user_id'  => $user_id,
				'per_page' => self::LIMIT,
			)
		);
		$failed     = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		return $failed ? null : $result;
	}

	/**
	 * Print the rows: When, What, IP address, Browser.
	 *
	 * @param array<int, array<string, mixed>> $rows Events from Store::query().
	 */
	private static function table( array $rows ): void {
		$columns = array(
			'when' => __( 'When', 'performant-activity-log' ),
			'what' => __( 'What', 'performant-activity-log' ),
			'ip'   => __( 'IP address', 'performant-activity-log' ),
			'ua'   => __( 'Browser', 'performant-activity-log' ),
		);
		echo '<table class="widefat striped perflog-profile"><thead><tr>';
		foreach ( $columns as $key => $label ) {
			printf( '<th scope="col" class="column-%s">%s</th>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $rows as $row ) {
			$time = (int) strtotime( (string) $row['ts'] . ' UTC' );
			// Someone else's attempt on this account: the address and browser are theirs, not the user's.
			$theirs = 'login_failed' === (string) $row['action'];
			echo '<tr class="perflog-profile-event">';
			printf( '<td class="column-when"><time datetime="%s">%s</time></td>', esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $time ) ), esc_html( (string) wp_date( $format, $time ) ) );
			printf( '<td class="column-what">%s</td>', esc_html( (string) $row['summary'] ) );
			printf( '<td class="column-ip">%s</td>', esc_html( $theirs ? '' : (string) $row['ip'] ) );
			printf( '<td class="column-ua">%s</td>', esc_html( $theirs ? '' : (string) $row['ua_short'] ) );
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Print "Showing X of N" and, for users who can see the log, a link to it filtered to them.
	 *
	 * @param int $user_id User.
	 * @param int $shown   Rows shown.
	 * @param int $total   Rows in all.
	 */
	private static function footer( int $user_id, int $shown, int $total ): void {
		/* translators: 1: events shown, 2: events in all. */
		$showing = sprintf( __( 'Showing %1$s of %2$s', 'performant-activity-log' ), number_format_i18n( $shown ), number_format_i18n( $total ) );
		echo '<p>' . esc_html( $showing );
		if ( current_user_can( LogScreen::capability() ) ) {
			printf( ' <a href="%s">%s</a>', esc_url( LogFilters::url( array( 'user_id' => $user_id ) ) ), esc_html__( 'View all in Tools → Activity Log', 'performant-activity-log' ) );
		}
		echo '</p>';
	}
}
