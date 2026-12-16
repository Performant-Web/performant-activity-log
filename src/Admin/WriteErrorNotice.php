<?php
/**
 * The failed-write notice on Tools → Activity Log, and its Dismiss (SPEC §3 P4, §7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Recorder;

/**
 * Shows what Recorder stored in `perflog_write_error` when the database refused a write: how many
 * events were lost, when, and the database's (masked) reason, with a Dismiss button. One query
 * (the option is not autoloaded), on the log screen only (SPEC §5.6).
 */
final class WriteErrorNotice {

	public const DISMISS_ACTION = 'perflog_dismiss_write_error';

	/**
	 * Admin-post handler for Dismiss: forget the failed write, then back to the screen.
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( LogScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION );
		delete_option( Recorder::WRITE_ERROR_OPTION );
		wp_safe_redirect( LogFilters::url() );
		exit;
	}

	/**
	 * Print the notice with its Dismiss button, when a write failed.
	 */
	public static function render(): void {
		$error = get_option( Recorder::WRITE_ERROR_OPTION );
		if ( ! is_array( $error ) ) {
			return;
		}
		?>
		<div class="notice notice-error inline perflog-write-error">
			<p><?php echo esc_html( self::text( $error ) ) . ' ' . wp_kses_post( LogScreen::help_link() ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::DISMISS_ACTION ); ?>" />
				<?php wp_nonce_field( self::DISMISS_ACTION ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Dismiss', 'performant-activity-log' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * The notice's sentence.
	 *
	 * @param array<mixed> $error The stored option: `ts` (UTC), `dropped`, `message`.
	 */
	private static function text( array $error ): string {
		$dropped = max( 1, (int) ( $error['dropped'] ?? 1 ) );
		$when    = strtotime( (string) ( $error['ts'] ?? '' ) . ' UTC' );
		$reason  = (string) ( $error['message'] ?? '' );
		return sprintf(
			/* translators: 1: number of events, already formatted; 2: local date and time; 3: the database's error message. */
			_n( '%1$s event could not be saved, most recently on %2$s. The database said: %3$s.', '%1$s events could not be saved, most recently on %2$s. The database said: %3$s.', $dropped, 'performant-activity-log' ),
			number_format_i18n( $dropped ),
			(string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false === $when ? time() : $when ),
			'' === $reason ? __( 'no reason given', 'performant-activity-log' ) : $reason
		);
	}
}
