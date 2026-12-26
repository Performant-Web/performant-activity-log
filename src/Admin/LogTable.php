<?php
/**
 * The log screen's table of events, each with a details row.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

/**
 * Prints events as rows: When, Who, What, Type, IP address. Each event is followed by a hidden
 * details row that its "Details" button opens (assets/js/admin-log.js). Every value is escaped.
 */
final class LogTable {

	/**
	 * Print the table, or the empty state.
	 *
	 * @param array<int, array<string, mixed>> $rows     Events from Store::query().
	 * @param bool                             $filtered Whether a filter is set.
	 * @param bool                             $history  Whether this is one setting's history.
	 */
	public static function render( array $rows, bool $filtered, bool $history = false ): void {
		if ( array() === $rows ) {
			$empty = $history
				? __( 'No recorded changes for this setting.', 'performant-activity-log' )
				: ( $filtered
				? __( 'No events match these filters.', 'performant-activity-log' )
				: __( 'Nothing logged yet. Events appear here as people change things on your site.', 'performant-activity-log' ) );
			printf( '<p class="perflog-empty">%s</p>', esc_html( $empty ) );
			return;
		}
		$columns = self::columns();
		echo '<table class="widefat perflog-log"><thead><tr>';
		foreach ( $columns as $key => $label ) {
			printf( '<th scope="col" class="column-%s">%s</th>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $rows as $row ) {
			self::row( $row, $format, $columns );
		}
		echo '</tbody></table>';
	}

	/**
	 * The column headings by key.
	 *
	 * @return array<string, string>
	 */
	private static function columns(): array {
		return array(
			'when' => __( 'When', 'performant-activity-log' ),
			'who'  => __( 'Who', 'performant-activity-log' ),
			'what' => __( 'What', 'performant-activity-log' ),
			'type' => __( 'Type', 'performant-activity-log' ),
			'ip'   => __( 'IP address', 'performant-activity-log' ),
		);
	}

	/**
	 * Print one event and its details row.
	 *
	 * @param array<string, mixed>  $row     Event.
	 * @param string                $format  Date and time format.
	 * @param array<string, string> $columns Column headings by key.
	 */
	private static function row( array $row, string $format, array $columns ): void {
		$details = 'perflog-details-' . (int) $row['id'];
		$time    = (int) strtotime( (string) $row['ts'] . ' UTC' );
		$label   = '' !== (string) $row['user_label']
			? (string) $row['user_label']
			/* translators: %d: user ID. */
			: sprintf( __( 'User %d', 'performant-activity-log' ), (int) $row['user_id'] );

		echo '<tr class="perflog-event">';
		printf( '<td class="column-when" data-colname="%s"><time datetime="%s">%s</time></td>', esc_attr( $columns['when'] ), esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $time ) ), esc_html( (string) wp_date( $format, $time ) ) );
		printf( '<td class="column-who" data-colname="%s"><a href="%s">%s</a></td>', esc_attr( $columns['who'] ), esc_url( LogFilters::url( array( 'user_id' => (int) $row['user_id'] ) ) ), esc_html( $label ) );
		printf(
			'<td class="column-what" data-colname="%4$s">%1$s <button type="button" class="button-link perflog-toggle" aria-expanded="false" aria-controls="%2$s">%3$s<span class="screen-reader-text">: %1$s</span></button></td>',
			esc_html( (string) $row['summary'] ),
			esc_attr( $details ),
			esc_html__( 'Details', 'performant-activity-log' ),
			esc_attr( $columns['what'] )
		);
		printf( '<td class="column-type" data-colname="%s">%s</td>', esc_attr( $columns['type'] ), esc_html( (string) $row['type'] ) );
		printf( '<td class="column-ip" data-colname="%s">%s</td>', esc_attr( $columns['ip'] ), esc_html( (string) $row['ip'] ) );
		echo '</tr>';

		printf( '<tr id="%s" class="perflog-details" hidden><td colspan="5">', esc_attr( $details ) );
		self::details( $row );
		echo '</td></tr>';
	}

	/**
	 * Print an event's details: its data, the browser, the before/after diffs (LogDiff), and the
	 * object with links to its own screen (ObjectLink) and to its events.
	 *
	 * @param array<string, mixed> $row Event.
	 */
	private static function details( array $row ): void {
		list( $diff, $data ) = LogDiff::split( $row );
		// Pairs, not a map: a data field may share a name with one of ours.
		$items = array();
		foreach ( $data as $name => $value ) {
			$items[] = array( (string) $name, self::value( $value ) );
		}
		$items[] = array( __( 'Browser', 'performant-activity-log' ), (string) $row['ua_short'] );
		$items[] = array( __( 'Object type', 'performant-activity-log' ), (string) $row['object_type'] );
		$items[] = array( __( 'Object ID', 'performant-activity-log' ), (string) $row['object_id'] );

		echo '<dl class="perflog-data">';
		foreach ( $items as list( $name, $value ) ) {
			if ( '' !== $value ) {
				printf( '<dt>%s</dt><dd>%s</dd>', esc_html( $name ), esc_html( $value ) );
			}
		}
		echo '</dl>';
		echo $diff; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LogDiff escapes every value; core's wp_text_diff() escapes the text.

		if ( '' !== (string) $row['object_type'] ) {
			$url = LogFilters::url(
				array(
					'object_type' => (string) $row['object_type'],
					'object_id'   => (string) $row['object_id'],
				)
			);

			$open = ObjectLink::url( $row );
			echo '<p>';
			if ( '' !== $open ) {
				printf( '<a href="%s">%s</a> ', esc_url( $open ), esc_html__( 'Open this item', 'performant-activity-log' ) );
			}
			printf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Show everything for this item', 'performant-activity-log' ) );
			if ( SettingsHistory::has_history( $row ) ) {
				printf( ' <a href="%s">%s</a>', esc_url( SettingsHistory::url( (string) $row['object_id'] ) ), esc_html__( 'History', 'performant-activity-log' ) );
			}
			if ( SettingsHistory::can_offer_restore( $row ) ) {
				printf( ' <a class="button" href="%s">%s</a>', esc_url( SettingsHistory::restore_url( (int) $row['id'] ) ), esc_html__( 'Restore the earlier value', 'performant-activity-log' ) );
			}
			echo '</p>';
		}
		self::similar_link( $row );
	}

	/**
	 * Print the link to events like this one: same type and action, and the same object when it has one.
	 *
	 * @param array<string, mixed> $row Event.
	 */
	private static function similar_link( array $row ): void {
		$values = array(
			'type'         => (string) $row['type'],
			'event_action' => (string) $row['action'],
		);
		if ( '' !== (string) $row['object_type'] ) {
			$values['object_type'] = (string) $row['object_type'];
			$values['object_id']   = (string) $row['object_id'];
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( LogFilters::url( $values ) ), esc_html__( 'Similar events', 'performant-activity-log' ) );
	}

	/**
	 * A data value as text: scalars as they are, anything else as JSON.
	 *
	 * @param mixed $value Value.
	 */
	private static function value( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
