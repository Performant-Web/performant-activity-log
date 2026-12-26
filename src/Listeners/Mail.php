<?php
/**
 * Failed emails, as `email` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Recorder;

/**
 * Turns core's wp_mail_failed into an event (F15). Stores counts and codes only: never an address,
 * subject, message, header or error text, which can hold personal data or secrets (Must never 1).
 */
final class Mail {

	/** How long failures with the same code and source fold into one row. */
	public const COLLAPSE_SECONDS = 600;

	/**
	 * Hook up. Adding the hook costs no query.
	 */
	public function hook(): void {
		add_action( 'wp_mail_failed', array( $this, 'failed' ) );
	}

	/**
	 * A send failed.
	 *
	 * @param mixed $error The WP_Error from wp_mail().
	 */
	public function failed( $error ): void {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}
		$info   = $error->get_error_data();
		$info   = is_array( $info ) ? $info : array();
		$source = self::source();
		$data   = array(
			'recipients' => self::count_recipients( $info['to'] ?? array() ),
			'error_code' => self::error_code( $error, $info ),
		);
		if ( '' !== $source ) {
			$data['source'] = $source;
		}
		Recorder::collapse(
			array(
				'type'        => 'email',
				'action'      => 'failed',
				'summary'     => self::summary( $source, 1 ),
				'object_type' => 'mail',
				'object_id'   => '',
				'data'        => $data,
				'where'       => false,
			),
			self::COLLAPSE_SECONDS,
			static fn ( int $count ): string => self::summary( $source, $count ),
			array( 'error_code', 'source' )
		);
	}

	/**
	 * The summary of a failed email.
	 *
	 * @param string $source The sender, or ''.
	 * @param int    $count  Failures in the row.
	 * @return string
	 */
	public static function summary( string $source, int $count ): string {
		if ( 1 === $count ) {
			return '' === $source
				? __( 'An email could not be sent', 'performant-activity-log' )
				/* translators: %s: the plugin or screen that sent it. */
				: sprintf( __( 'An email could not be sent (%s)', 'performant-activity-log' ), $source );
		}
		return '' === $source
			/* translators: %d: number of failed emails. */
			? sprintf( __( 'An email could not be sent %d times', 'performant-activity-log' ), $count )
			/* translators: 1: number of failed emails, 2: the plugin or screen that sent them. */
			: sprintf( __( 'An email could not be sent %1$d times (%2$s)', 'performant-activity-log' ), $count, $source );
	}

	/**
	 * How many addresses; the addresses themselves are never kept.
	 *
	 * @param mixed $to An array of addresses or a comma-separated string.
	 */
	private static function count_recipients( $to ): int {
		if ( is_string( $to ) ) {
			$to = explode( ',', $to );
		}
		return is_array( $to ) ? count( array_filter( $to, static fn ( $one ): bool => '' !== trim( (string) ( is_scalar( $one ) ? $one : 'x' ) ) ) ) : 0;
	}

	/**
	 * PHPMailer's exception code when set and not 0, else the WP_Error's own code.
	 *
	 * @param \WP_Error            $error The error.
	 * @param array<string, mixed> $info  Its data.
	 */
	private static function error_code( \WP_Error $error, array $info ): string {
		$code = $info['phpmailer_exception_code'] ?? 0;
		return is_scalar( $code ) && '' !== (string) $code && '0' !== (string) $code ? (string) $code : (string) $error->get_error_code();
	}

	/**
	 * Who sent it, when known: a plugin's folder, `theme`, or core's screen. Read from a backtrace,
	 * which runs only now, after a send has failed.
	 */
	private static function source(): string {
		$roots = array_filter( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ), 'defined' );
		$dirs  = array_map( static fn ( string $name ): string => trailingslashit( (string) constant( $name ) ), $roots );
		$own   = trailingslashit( dirname( __DIR__, 2 ) );
		$files = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- once, after a failed send; no arguments kept.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : '';
			if ( '' !== $file ) {
				$files[] = $file;
			}
		}
		foreach ( $files as $file ) {
			foreach ( $dirs as $dir ) {
				$dir = wp_normalize_path( $dir );
				if ( str_starts_with( $file, $dir ) && ! str_starts_with( $file, wp_normalize_path( $own ) ) ) {
					$folder = strtok( substr( $file, strlen( $dir ) ), '/' );
					return false === $folder ? '' : $folder;
				}
			}
		}
		foreach ( $files as $file ) {
			foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
				if ( str_starts_with( $file, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
					return 'theme';
				}
			}
		}
		global $pagenow;
		return is_string( $pagenow ) ? $pagenow : '';
	}
}
