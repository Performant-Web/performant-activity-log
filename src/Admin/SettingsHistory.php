<?php
/**
 * Settings history (F19): the history view of one setting, a Log tab filter.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\SettingRestore;
use Performant\ActivityLog\Store;

/**
 * `tools.php?page=perflog&tab=log&history=<option>` is the Log tab filtered to `object_type`
 * `option` and `object_id` the name (the indexed pair). This class reads and builds that URL and
 * says when a row gets the History link; LogFilters applies the filter, LogTable prints the rows.
 * It also offers the restore button, prints the confirmation screen and handles its POST.
 */
final class SettingsHistory {

	public const ARG     = 'history';
	public const RESTORE = 'restore';
	public const ACTION  = 'perflog_restore_setting';
	public const RESULT  = 'perflog_restored';

	/**
	 * The option name in a request, or '' when the value is missing or not 1 to 191 characters.
	 *
	 * @param array<string, mixed> $request Unslashed GET parameters.
	 */
	public static function option_from( array $request ): string {
		$value = $request[ self::ARG ] ?? null;
		if ( ! is_string( $value ) ) {
			return '';
		}
		$name   = sanitize_text_field( $value );
		$length = mb_strlen( $name );
		return $length >= 1 && $length <= 191 ? $name : '';
	}

	/**
	 * The history view's URL for an option. Not escaped.
	 *
	 * @param string $option Option name.
	 */
	public static function url( string $option ): string {
		return LogFilters::url(
			array(
				'tab'     => 'log',
				self::ARG => $option,
			)
		);
	}

	/**
	 * Whether a row is a setting's event, which gets a History link.
	 *
	 * @param array<string, mixed> $row Event.
	 */
	public static function has_history( array $row ): bool {
		return 'setting' === (string) $row['type'] && 'option' === (string) $row['object_type'] && '' !== (string) $row['object_id'];
	}

	/**
	 * Whether the Restore button shows on a row. Decided from the row alone (no query): the rest of
	 * the rules are checked on the confirmation screen and on POST.
	 *
	 * @param array<string, mixed> $row Event.
	 */
	public static function can_offer_restore( array $row ): bool {
		if ( ! self::has_history( $row ) || ! in_array( (string) $row['action'], array( 'updated', 'deleted' ), true ) ) {
			return false;
		}
		$data = is_array( $row['data'] ?? null ) ? $row['data'] : array();
		if ( ! current_user_can( empty( $data['network'] ) ? 'manage_options' : 'manage_network_options' ) ) {
			return false;
		}
		if ( 'updated' === $row['action'] ) {
			foreach ( array( 'old', 'new' ) as $side ) {
				if ( ! array_key_exists( $side, $data ) || self::is_masked_or_cut( $data[ $side ] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * The confirmation screen's URL for an event. Not escaped.
	 *
	 * @param int $event_id Event ID.
	 */
	public static function restore_url( int $event_id ): string {
		return LogFilters::url(
			array(
				'tab'         => 'log',
				self::RESTORE => $event_id,
			)
		);
	}

	/**
	 * The event ID of a confirmation screen request, 0 for none.
	 */
	public static function restore_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a screen; the POST checks the nonce.
		return isset( $_GET[ self::RESTORE ] ) && is_string( $_GET[ self::RESTORE ] ) ? absint( wp_unslash( $_GET[ self::RESTORE ] ) ) : 0;
	}

	/**
	 * Print the confirmation screen: the current value beside the one to restore, and the form.
	 *
	 * @param int $event_id Event ID.
	 */
	public static function render_restore( int $event_id ): void {
		$plan = SettingRestore::preview( $event_id );
		printf( '<h2>%s</h2>', esc_html__( 'Restore the earlier value', 'performant-activity-log' ) );
		if ( '' !== $plan['option'] ) {
			printf( '<p>%s <code>%s</code></p>', esc_html__( 'Setting:', 'performant-activity-log' ), esc_html( $plan['option'] ) );
		}
		$back = '' !== $plan['option'] ? self::url( $plan['option'] ) : LogFilters::url();
		if ( '' !== $plan['error'] ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $plan['error'] ) );
			printf( '<p><a href="%s">%s</a></p>', esc_url( $back ), esc_html__( 'Back to the history', 'performant-activity-log' ) );
			return;
		}
		echo wp_text_diff( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's wp_text_diff() escapes the text.
			LogDiff::text( $plan['current'] ),
			LogDiff::text( $plan['value'] ),
			array(
				'title_left'  => esc_html__( 'Current value', 'performant-activity-log' ),
				'title_right' => esc_html__( 'Value to restore', 'performant-activity-log' ),
			)
		);
		printf( '<form method="post" action="%s" class="perflog-restore">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="event_id" value="%d" />', (int) $event_id );
		printf( '<input type="hidden" name="shown_hash" value="%s" />', esc_attr( $plan['hash'] ) );
		wp_nonce_field( self::ACTION . '_' . $event_id );
		printf( '<p><button type="submit" class="button button-primary">%s</button> <a href="%s">%s</a></p></form>', esc_html__( 'Restore', 'performant-activity-log' ), esc_url( $back ), esc_html__( 'Cancel', 'performant-activity-log' ) );
	}

	/**
	 * Admin-post handler: check the nonce and the capability, restore, and go back to the history.
	 */
	public static function handle_restore(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is checked on the next line, with this ID in its action.
		$event_id = isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
		check_admin_referer( self::ACTION . '_' . $event_id );
		$rows    = Store::query(
			array(
				'id'      => $event_id,
				'network' => true,
			)
		)['rows'];
		$event   = $rows[0] ?? null;
		$network = null !== $event && ! empty( $event['data']['network'] );
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		$hash   = isset( $_POST['shown_hash'] ) && is_string( $_POST['shown_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['shown_hash'] ) ) : '';
		$result = SettingRestore::restore( $event_id, $hash );
		$url    = null !== $event ? self::url( (string) $event['object_id'] ) : LogFilters::url();
		if ( ! $result['restored'] ) {
			set_transient( self::notice_key(), $result['message'], MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( self::RESULT, $result['restored'] ? '1' : '0', $url ), 303 );
		exit;
	}

	/**
	 * Print the notice a restore left, once. The message stays on the server; the URL has a flag.
	 */
	public static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a message.
		$flag = isset( $_GET[ self::RESULT ] ) && is_string( $_GET[ self::RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT ] ) ) : '';
		if ( '1' === $flag ) {
			printf( '<div class="notice notice-success inline"><p>%s</p></div>', esc_html__( 'Setting restored.', 'performant-activity-log' ) );
		} elseif ( '0' === $flag ) {
			$message = get_transient( self::notice_key() );
			delete_transient( self::notice_key() );
			$message = is_string( $message ) && '' !== $message ? $message : __( 'The setting could not be restored.', 'performant-activity-log' );
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * The transient that carries a refusal's reason to the next page, per user.
	 */
	private static function notice_key(): string {
		return 'perflog_restore_notice_' . get_current_user_id();
	}

	/**
	 * Whether a stored side is `[masked]` (at any depth) or was cut to its hash and size.
	 *
	 * @param mixed $value A stored value.
	 */
	private static function is_masked_or_cut( $value ): bool {
		if ( is_array( $value ) ) {
			if ( true === ( $value['truncated'] ?? null ) ) {
				return true;
			}
			foreach ( $value as $item ) {
				if ( self::is_masked_or_cut( $item ) ) {
					return true;
				}
			}
			return false;
		}
		return Masker::MASK === $value;
	}
}
