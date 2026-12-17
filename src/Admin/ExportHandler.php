<?php
/**
 * Export CSV and Export JSON on the log screen: the buttons and the download (F7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Export;
use Performant\ActivityLog\Store;

/**
 * Two nonced GET links that carry the Log tab's filters to admin-post.php, and the handler that
 * streams Export::write() to the browser as a file. The export is what the screen shows across all
 * its pages, on multisite the current site's rows. Hooked by LogScreen, in the admin only; records
 * nothing.
 */
final class ExportHandler {

	public const ACTION = 'perflog_export';

	/**
	 * The download URL for these filters, without the page. Not escaped.
	 *
	 * @param LogFilters $filters The current filters.
	 * @param string     $format  Export::CSV or Export::JSON.
	 */
	public static function url( LogFilters $filters, string $format ): string {
		$args = array_merge(
			array(
				'action' => self::ACTION,
				'format' => $format,
			),
			array_filter( $filters->values(), static fn( string $value ): bool => '' !== $value ),
			array( '_wpnonce' => wp_create_nonce( self::ACTION ) )
		);
		return add_query_arg( rawurlencode_deep( $args ), admin_url( 'admin-post.php' ) );
	}

	/**
	 * Print the two buttons, when the current view has events.
	 *
	 * @param LogFilters $filters The current filters.
	 * @param int        $total   Events the filters match.
	 */
	public static function render_buttons( LogFilters $filters, int $total ): void {
		if ( $total < 1 ) {
			return;
		}
		printf(
			'<p class="perflog-export"><a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a></p>',
			esc_url( self::url( $filters, Export::CSV ) ),
			esc_html__( 'Export CSV', 'performant-activity-log' ),
			esc_url( self::url( $filters, Export::JSON ) ),
			esc_html__( 'Export JSON', 'performant-activity-log' )
		);
	}

	/**
	 * Admin-post handler: drop any output buffered so far, send the file, stop.
	 */
	public static function download(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		self::send();
		exit;
	}

	/**
	 * Check the request, then send the headers and the file. On a missing table, redirect to the
	 * Log tab, where the notice with Repair shows.
	 */
	public static function send(): void {
		if ( ! current_user_can( LogScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with a fixed list; LogFilters validates the rest.
		$request = wp_unslash( $_GET );
		$format  = is_string( $request['format'] ?? null ) ? $request['format'] : '';
		if ( ! in_array( $format, Export::FORMATS, true ) ) {
			wp_die( esc_html__( 'Unknown export format.', 'performant-activity-log' ), '', array( 'response' => 400 ) );
		}
		if ( ! Store::exists() ) {
			wp_safe_redirect( LogFilters::url() );
			return;
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			foreach ( self::headers( $format ) as $name => $value ) {
				header( "{$name}: {$value}" );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the response body.
		$stream = fopen( 'php://output', 'w' );
		if ( false !== $stream ) {
			Export::write( ( new LogFilters( $request ) )->query_args(), $format, $stream );
		}
	}

	/**
	 * The file's headers: type, an attachment name with the site's host and the UTC time, nosniff.
	 *
	 * @param string $format Export::CSV or Export::JSON.
	 * @return array<string, string>
	 */
	public static function headers( string $format ): array {
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$name = sprintf( 'activity-log-%s-%s.%s', $host, gmdate( 'YmdHis' ), $format );
		return array(
			'Content-Type'           => ( Export::CSV === $format ? 'text/csv' : 'application/json' ) . '; charset=utf-8',
			'Content-Disposition'    => 'attachment; filename="' . $name . '"',
			'X-Content-Type-Options' => 'nosniff',
		);
	}
}
