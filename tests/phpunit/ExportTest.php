<?php
/**
 * Export: every event the filters match, as CSV or JSON, in batches of a page.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Export;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Export.
 */
class ExportTest extends StoreTestCase {

	// phpcs:disable WordPress.WP.AlternativeFunctions -- streams in memory, which the export writes to.

	private const BOM = "\xEF\xBB\xBF";

	/**
	 * Seed $count events, one second apart from 2026-12-01 00:00:00 (UTC), with two of them sharing
	 * each time so the order by id shows too. Odd ones are user 2's `auth` events.
	 *
	 * @param int $count How many.
	 */
	private function seed( int $count ): void {
		$events = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$events[] = $this->event(
				array(
					'ts'      => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 00:00:00 UTC' ) + intdiv( $i, 2 ) ),
					'summary' => "Event {$i}",
					'user_id' => $i % 2 ? 2 : 1,
					'type'    => $i % 2 ? 'auth' : 'post',
				)
			);
		}
		Store::insert_many( $events );
	}

	/**
	 * Run an export into memory.
	 *
	 * @param array<string, mixed> $args   Filters.
	 * @param string               $format Format.
	 * @return array{0: int, 1: string} Events written, and the output.
	 */
	private function export( array $args, string $format ): array {
		$stream = fopen( 'php://memory', 'w+b' );
		$count  = Export::write( $args, $format, $stream );
		rewind( $stream );
		$output = (string) stream_get_contents( $stream );
		fclose( $stream );
		return array( $count, $output );
	}

	/**
	 * The CSV output's rows after the BOM, header first, as arrays.
	 *
	 * @param string $csv The output.
	 * @return array<int, array<int, string|null>>
	 */
	private static function csv_rows( string $csv ): array {
		$stream = fopen( 'php://memory', 'w+b' );
		fwrite( $stream, substr( $csv, strlen( self::BOM ) ) );
		rewind( $stream );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $stream, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$rows[] = $row;
		}
		fclose( $stream );
		return $rows;
	}

	/**
	 * IDs from Store::query() for the filters, every page, newest first.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return int[]
	 */
	private static function expected_ids( array $args ): array {
		$ids = array();
		for ( $page = 1; ; $page++ ) {
			$paged = array(
				'per_page' => 100,
				'page'     => $page,
			);
			$rows  = Store::query( array_merge( $args, $paged ) )['rows'];
			array_push( $ids, ...array_column( $rows, 'id' ) );
			if ( count( $rows ) < 100 ) {
				return $ids;
			}
		}
	}

	public function test_120_events_as_csv_newest_first() {
		$this->seed( 120 );
		list( $count, $csv ) = $this->export( array(), Export::CSV );

		$this->assertSame( 120, $count );
		$this->assertStringStartsWith( self::BOM, $csv );
		$rows = self::csv_rows( $csv );
		$this->assertSame( Export::COLUMNS, $rows[0] );
		$this->assertCount( 121, $rows );
		$ids = array_map( 'intval', array_column( array_slice( $rows, 1 ), 0 ) );
		$this->assertSame( self::expected_ids( array() ), $ids );
		$this->assertSame( 'Event 1', $rows[120][8] );
		$this->assertSame( array( 'id', 'ts', 'user_id', 'user', 'type', 'action', 'object_type', 'object_id', 'summary', 'ip', 'browser', 'data' ), Export::COLUMNS );
		$this->assertSame( array( '120', '2026-12-01 00:01:00', '1', 'admin', 'post', 'updated', 'post', '42', 'Event 120', '203.0.113.0', 'Firefox on Linux', '{"title":["Hello","Hello world"]}' ), $rows[1] );
	}

	public function test_120_events_as_json_in_the_same_order() {
		$this->seed( 120 );
		list( $count, $json ) = $this->export( array(), Export::JSON );

		$this->assertSame( 120, $count );
		$items = json_decode( $json, true );
		$this->assertIsArray( $items );
		$this->assertCount( 120, $items );
		$this->assertSame( self::expected_ids( array() ), array_column( $items, 'id' ) );
		$this->assertSame( Export::COLUMNS, array_keys( $items[0] ) );
		$this->assertSame( 1, $items[0]['user_id'] );
		$this->assertSame( array( 'title' => array( 'Hello', 'Hello world' ) ), $items[0]['data'] );
		$this->assertSame( 'Firefox on Linux', $items[0]['browser'] );
	}

	public function test_empty_data_is_an_object_in_json() {
		Store::insert_many( array( $this->event( array( 'data' => array() ) ) ) );
		list( , $json ) = $this->export( array(), Export::JSON );
		$this->assertStringContainsString( '"data":{}', $json );
	}

	public function test_filters_export_what_the_query_counts() {
		$this->seed( 120 );
		$filters = array(
			array( 'user_id' => 2 ),
			array( 'type' => 'post' ),
			array( 'search' => 'Event 11' ),
			array(
				'since' => '2026-12-01 00:00:10',
				'until' => '2026-12-01 00:00:40',
			),
		);
		foreach ( $filters as $args ) {
			$total            = Store::query( $args )['total'];
			list( $n, $csv )  = $this->export( $args, Export::CSV );
			list( $m, $json ) = $this->export( $args, Export::JSON );
			$csv_ids          = array_map( 'intval', array_column( array_slice( self::csv_rows( $csv ), 1 ), 0 ) );
			$this->assertGreaterThan( 0, $total );
			$this->assertSame( $total, $n );
			$this->assertSame( $total, $m );
			$this->assertSame( self::expected_ids( $args ), $csv_ids );
			$this->assertSame( self::expected_ids( $args ), array_column( json_decode( $json, true ), 'id' ) );
		}
	}

	public function test_page_and_per_page_are_ignored() {
		$this->seed( 60 );
		list( $count ) = $this->export(
			array(
				'page'     => 2,
				'per_page' => 10,
			),
			Export::CSV
		);
		$this->assertSame( 60, $count );
	}

	public function test_reads_in_batches_of_50() {
		$this->seed( 120 );
		$reads = array();
		$spy   = static function ( $sql ) use ( &$reads ) {
			if ( str_starts_with( (string) $sql, 'SELECT * FROM ' . Store::table() ) ) {
				$reads[] = (string) $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$this->export( array(), Export::JSON );
		remove_filter( 'query', $spy );

		$this->assertCount( 3, $reads );
		foreach ( $reads as $i => $sql ) {
			$this->assertStringEndsWith( 'LIMIT 50 OFFSET ' . ( 50 * $i ), $sql );
		}
	}

	public function test_csv_cell_guards_formulas() {
		foreach ( array( '=1+1', '+1', '-1', '@SUM(A1)', "\tx", "\rx" ) as $value ) {
			$this->assertSame( "'" . $value, Export::csv_cell( $value ), $value );
		}
		foreach ( array( 'a=1', '1-2', '' ) as $value ) {
			$this->assertSame( $value, Export::csv_cell( $value ), $value );
		}
	}

	public function test_a_formula_summary_exports_guarded() {
		Store::insert_many( array( $this->event( array( 'summary' => '=HYPERLINK("x")' ) ) ) );
		list( , $csv ) = $this->export( array(), Export::CSV );
		$this->assertSame( "'=HYPERLINK(\"x\")", self::csv_rows( $csv )[1][8] );
		list( , $json ) = $this->export( array(), Export::JSON );
		$this->assertSame( '=HYPERLINK("x")', json_decode( $json, true )[0]['summary'] );
	}

	public function test_masked_values_and_utf8_round_trip() {
		Store::insert_many(
			array(
				$this->event(
					array(
						'type'        => 'setting',
						'object_type' => 'option',
						'object_id'   => 'api_key',
						'summary'     => 'Café 日本',
						'data'        => array( 'value' => array( '[masked]', '[masked]' ) ),
					)
				),
			)
		);
		list( , $csv ) = $this->export( array(), Export::CSV );
		$this->assertStringStartsWith( self::BOM, $csv );
		$row = self::csv_rows( $csv )[1];
		$this->assertSame( 'Café 日本', $row[8] );
		$this->assertSame( '{"value":["[masked]","[masked]"]}', $row[11] );

		list( , $json ) = $this->export( array(), Export::JSON );
		$this->assertStringContainsString( 'Café 日本', $json );
		$item = json_decode( $json, true )[0];
		$this->assertSame( array( 'value' => array( '[masked]', '[masked]' ) ), $item['data'] );
	}

	public function test_no_events() {
		list( $count, $csv ) = $this->export( array(), Export::CSV );
		$this->assertSame( 0, $count );
		$this->assertSame( self::BOM . implode( ',', Export::COLUMNS ) . "\n", $csv );

		list( $count, $json ) = $this->export( array(), Export::JSON );
		$this->assertSame( 0, $count );
		$this->assertSame( '[]', $json );
	}

	public function test_a_missing_table_gives_valid_empty_output_without_notices() {
		$this->drop_table();
		list( $count, $json ) = $this->export( array(), Export::JSON );
		$this->assertSame( 0, $count );
		$this->assertSame( array(), json_decode( $json, true ) );
		list( $count, $csv ) = $this->export( array(), Export::CSV );
		$this->assertSame( 0, $count );
		$this->assertCount( 1, self::csv_rows( $csv ) );
	}

	public function test_an_event_recorded_during_the_export_is_left_out() {
		$this->seed( 120 );
		global $wpdb;
		$added = false;
		$late  = function ( $sql ) use ( &$added ) {
			if ( ! $added && str_starts_with( (string) $sql, 'SELECT * FROM ' . Store::table() ) ) {
				$added = true;
				$event = array(
					'ts'      => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
					'summary' => 'Late',
				);
				Store::insert_many( array( $this->event( $event ) ) );
			}
			return $sql;
		};
		add_filter( 'query', $late );
		list( $count, $json ) = $this->export( array(), Export::JSON );
		remove_filter( 'query', $late );

		$this->assertTrue( $added );
		$ids = array_column( json_decode( $json, true ), 'id' );
		$this->assertSame( 120, $count );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
		$this->assertNotContains( 'Late', array_column( json_decode( $json, true ), 'summary' ) );
		$this->assertSame( 121, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_a_later_until_is_lowered_to_now_and_an_earlier_one_kept() {
		$this->seed( 4 );
		Store::insert_many( array( $this->event( array( 'ts' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ) ) ) );
		list( $count ) = $this->export( array( 'until' => '2099-01-01 00:00:00' ), Export::CSV );
		$this->assertSame( 4, $count );
		list( $count ) = $this->export( array( 'until' => '2026-12-01 00:00:01' ), Export::CSV );
		$this->assertSame( 3, $count );
	}

	public function test_an_unknown_format_throws() {
		$this->expectException( \InvalidArgumentException::class );
		$this->export( array(), 'xml' );
	}

	public function test_multisite_exports_only_the_current_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->seed( 3 );
		Store::insert_many( array( $this->event( array( 'site_id' => 99 ) ) ) );
		list( $count, $json ) = $this->export( array(), Export::JSON );
		$this->assertSame( 3, $count );
		$this->assertCount( 3, json_decode( $json, true ) );
	}
}
