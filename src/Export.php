<?php
/**
 * Export: every event a set of filters matches, as CSV or JSON, written to a stream in batches.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

use Performant\ActivityLog\Admin\LogScreen;

/**
 * Reads through Store::query() only, a page of the log screen at a time, and writes each batch
 * before reading the next, so memory stays flat at any row cap (SPEC §6 F7). Values are written as
 * stored, already masked. No hooks; the caller checks the capability and nonce. Records nothing.
 */
final class Export {

	public const CSV     = 'csv';
	public const JSON    = 'json';
	public const FORMATS = array( self::CSV, self::JSON );

	/** The columns, in order: CSV's header and JSON's keys. */
	public const COLUMNS = array( 'id', 'ts', 'user_id', 'user', 'type', 'action', 'object_type', 'object_id', 'summary', 'ip', 'browser', 'data' );

	/** UTF-8's byte-order mark, so Excel reads accents correctly. */
	private const BOM = "\xEF\xBB\xBF";

	/** Characters that make a spreadsheet read a cell as a formula. */
	private const FORMULA_STARTS = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * Write every event the filters match, newest first.
	 *
	 * @param array<string, mixed> $args   Store::query() filters (Admin\LogFilters::query_args()); `page` and `per_page` are ignored.
	 * @param string               $format Export::CSV or Export::JSON.
	 * @param resource             $stream An open, writable stream.
	 * @return int Events written.
	 * @throws \InvalidArgumentException For a format not in FORMATS.
	 */
	public static function write( array $args, string $format, $stream ): int {
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown export format.' );
		}
		$args = self::frozen( $args );
		$csv  = self::CSV === $format;
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream the caller opened, such as php://output.
		fwrite( $stream, $csv ? self::BOM : '[' );
		if ( $csv ) {
			self::csv_line( $stream, self::COLUMNS );
		}
		$count = 0;
		for ( $page = 1; ; $page++ ) {
			$rows = self::batch( $args, $page );
			foreach ( $rows as $row ) {
				$item = self::item( $row );
				if ( $csv ) {
					self::csv_line( $stream, $item );
				} else {
					fwrite( $stream, ( $count ? ',' : '' ) . self::json( $item ) );
				}
				++$count;
			}
			if ( count( $rows ) < LogScreen::PER_PAGE ) {
				break;
			}
		}
		if ( ! $csv ) {
			fwrite( $stream, ']' );
		}
		// phpcs:enable
		return $count;
	}

	/**
	 * A CSV cell guarded against formula injection: a `'` before a value a spreadsheet would run.
	 *
	 * @param string $value The cell's value.
	 */
	public static function csv_cell( string $value ): string {
		return '' !== $value && in_array( $value[0], self::FORMULA_STARTS, true ) ? "'" . $value : $value;
	}

	/**
	 * The filters with no paging, and `until` no later than now, so events recorded while the
	 * export runs do not shift the pages. `until` is the current second and Store::query() uses
	 * `ts <= until`, so an event stamped in that same second can still shift a page: the same
	 * accepted risk as the failed-login bump.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array<string, mixed>
	 */
	private static function frozen( array $args ): array {
		unset( $args['page'], $args['per_page'] );
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( ! isset( $args['until'] ) || '' === $args['until'] || (string) $args['until'] > $now ) {
			$args['until'] = $now;
		}
		return $args;
	}

	/**
	 * One page of rows; none when the query fails, as when the table is missing. Prints nothing.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @param int                  $page Page, from 1.
	 * @return array<int, array<string, mixed>>
	 */
	private static function batch( array $args, int $page ): array {
		global $wpdb;
		$args['per_page'] = LogScreen::PER_PAGE;
		$args['page']     = $page;
		$suppressed       = $wpdb->suppress_errors( true );
		$rows             = Store::query( $args )['rows'];
		$failed           = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		return $failed ? array() : $rows;
	}

	/**
	 * A row as exported, keyed by COLUMNS: IDs as ints, `data` as an array, the rest as strings.
	 *
	 * @param array<string, mixed> $row Row from Store::query().
	 * @return array<string, mixed>
	 */
	private static function item( array $row ): array {
		$names = array(
			'user'    => 'user_label',
			'browser' => 'ua_short',
		);
		$item  = array();
		foreach ( self::COLUMNS as $column ) {
			$value           = $row[ $names[ $column ] ?? $column ] ?? '';
			$item[ $column ] = is_scalar( $value ) ? (string) $value : $value;
		}
		$item['id']      = (int) $item['id'];
		$item['user_id'] = (int) $item['user_id'];
		$item['data']    = is_array( $row['data'] ?? null ) ? $row['data'] : array();
		return $item;
	}

	/**
	 * JSON, with slashes and Unicode as they are; `data` as an object even when empty.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	private static function json( array $item ): string {
		if ( array() === $item['data'] ) {
			$item['data'] = new \stdClass();
		}
		return (string) wp_json_encode( $item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * One CSV line, every cell guarded; quoting as RFC 4180 (no escape character).
	 *
	 * @param resource                 $stream Stream.
	 * @param array<int|string, mixed> $cells  Cells; `data` becomes its JSON.
	 */
	private static function csv_line( $stream, array $cells ): void {
		$line = array();
		foreach ( $cells as $key => $cell ) {
			$text   = is_array( $cell ) ? (string) wp_json_encode( 'data' === $key && array() === $cell ? new \stdClass() : $cell, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : (string) $cell;
			$line[] = self::csv_cell( $text );
		}
		fputcsv( $stream, $line, ',', '"', '' );
	}
}
