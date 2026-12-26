<?php
/**
 * Store: the one-statement insert, the bump and the reads.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Store.
 */
class StoreTest extends StoreTestCase {

	public function test_exists_is_false_without_the_table() {
		$this->drop_table();
		$this->assertFalse( Store::exists() );
	}

	public function test_insert_many_writes_every_event_in_one_query() {
		global $wpdb;
		// Non-ASCII text would make wpdb look up the table's charset first: a second query.
		$events = array(
			$this->event( array( 'summary' => 'Café ☕' ) ),
			$this->event( array( 'summary' => 'Two' ) ),
			$this->event( array( 'summary' => 'Three 🎉' ) ),
		);
		$this->forget_table_charsets();

		$queries = $wpdb->num_queries;
		$this->assertSame( 3, Store::insert_many( $events ) );
		$this->assertSame( 1, $wpdb->num_queries - $queries );

		$result = Store::query();
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( array( 'Three 🎉', 'Two', 'Café ☕' ), array_column( $result['rows'], 'summary' ) );
	}

	public function test_bump_with_non_ascii_text_runs_two_queries() {
		global $wpdb;
		$event   = $this->event(
			array(
				'ts'        => gmdate( 'Y-m-d H:i:s' ),
				'object_id' => 'zoë',
			)
		);
		$summary = static fn ( int $count ): string => "Échecs : {$count}";

		foreach ( array( 'the lookup, then the insert', 'the lookup, then the update' ) as $case ) {
			$this->forget_table_charsets();
			$queries = $wpdb->num_queries;
			Store::bump( array( 'type', 'action', 'object_id' ), 900, $event, $summary );
			$this->assertSame( 2, $wpdb->num_queries - $queries, $case );
		}
		$result = Store::query();
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 'Échecs : 2', $result['rows'][0]['summary'] );
	}

	public function test_bump_with_data_keys_folds_only_rows_whose_keys_match() {
		$event   = $this->event(
			array(
				'ts'   => gmdate( 'Y-m-d H:i:s' ),
				'data' => array( 'error_code' => '2' ),
			)
		);
		$other   = $this->event(
			array(
				'ts'   => gmdate( 'Y-m-d H:i:s' ),
				'data' => array( 'error_code' => '3' ),
			)
		);
		$summary = static fn ( int $count ): string => "n={$count}";

		Store::bump( array( 'type', 'action' ), 900, $event, $summary, array( 'error_code', 'source' ) );
		Store::bump( array( 'type', 'action' ), 900, $event, $summary, array( 'error_code', 'source' ) );
		Store::bump( array( 'type', 'action' ), 900, $other, $summary, array( 'error_code', 'source' ) );

		$rows = Store::query()['rows'];
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'n=2', 'Updated “Hello world”' ), array( $rows[1]['summary'], $rows[0]['summary'] ) );
	}

	public function test_insert_many_with_no_events_runs_no_query() {
		global $wpdb;
		$queries = $wpdb->num_queries;
		$this->assertSame( 0, Store::insert_many( array() ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	public function test_rows_round_trip_with_data_decoded() {
		Store::insert_many( array( $this->event() ) );
		$row = Store::query()['rows'][0];

		$this->assertSame( array( 'title' => array( 'Hello', 'Hello world' ) ), $row['data'] );
		$this->assertSame( 1, $row['user_id'] );
		$this->assertSame( get_current_blog_id(), $row['site_id'] );
		$this->assertSame( '2026-12-01 10:00:00', $row['ts'] );
		$this->assertSame( 'Firefox on Linux', $row['ua_short'] );
	}

	public function test_strings_longer_than_their_column_are_cut_to_fit() {
		$long                = str_repeat( 'é', 300 );
		$event               = $this->event();
		$event['summary']    = $long;
		$event['object_id']  = $long;
		$event['user_label'] = $long;
		$this->assertSame( 1, Store::insert_many( array( $event ) ) );
		$row = Store::query()['rows'][0];

		$this->assertSame( str_repeat( 'é', 255 ), $row['summary'] );
		$this->assertSame( str_repeat( 'é', 191 ), $row['object_id'] );
		$this->assertSame( str_repeat( 'é', 100 ), $row['user_label'] );
	}

	public function test_a_missing_table_writes_nothing_says_nothing_and_stores_nothing() {
		global $wpdb;
		$this->drop_table();

		$stored = 0;
		$count  = static function () use ( &$stored ) {
			++$stored;
		};
		foreach ( array( 'added_option', 'updated_option', 'add_site_option', 'update_site_option', 'setted_transient', 'setted_site_transient' ) as $hook ) {
			add_action( $hook, $count );
		}
		$log      = (string) tempnam( get_temp_dir(), 'perflog' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$queries  = $wpdb->num_queries;

		$written = Store::insert_many( array( $this->event() ) );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertSame( 0, $written );
		$this->assertSame( 1, $wpdb->num_queries - $queries );
		$this->assertSame( '', (string) file_get_contents( $log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 0, $stored );
		wp_delete_file( $log );

		$this->without_temporary_tables( array( Store::class, 'install' ) );
		$this->assertSame( 1, Store::insert_many( array( $this->event() ) ) );
	}
}
