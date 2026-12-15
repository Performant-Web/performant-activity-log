<?php
/**
 * Store: the table, the one-statement insert, and the admin-only version check.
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

	public function test_install_creates_the_table_with_its_four_indexes() {
		global $wpdb;
		$this->assertTrue( Store::exists() );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );

		$indexes = array();
		foreach ( $wpdb->get_results( 'SHOW INDEX FROM ' . Store::table() ) as $index ) { // phpcs:ignore WordPress.DB
			$indexes[ $index->Key_name ][ (int) $index->Seq_in_index ] = $index->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		$this->assertSame(
			array(
				'PRIMARY' => 'id',
				'ts'      => 'ts',
				'user_ts' => 'user_id,ts',
				'type_ts' => 'type,ts',
				'object'  => 'object_type,object_id',
			),
			array_map( static fn ( $columns ) => implode( ',', $columns ), $indexes )
		);
	}

	public function test_install_twice_changes_nothing() {
		$before = $this->create_table_sql();
		$this->without_temporary_tables( array( Store::class, 'install' ) );
		$this->assertSame( $before, $this->create_table_sql() );
	}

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

	public function test_maybe_upgrade_installs_when_the_version_differs() {
		$this->drop_table();
		update_site_option( Store::VERSION_OPTION, '0' );

		$this->without_temporary_tables( array( Store::class, 'maybe_upgrade' ) );

		$this->assertTrue( Store::exists() );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );
	}

	/**
	 * SPEC §8, +0 queries on admin screens other than ours (#40): on a single site the version is
	 * autoloaded, so admin_init's check reads it from memory. 0.1.0 stored it without autoload;
	 * the version bump makes maybe_upgrade() write it again, autoloaded.
	 */
	public function test_the_version_is_autoloaded_on_a_single_site_after_an_upgrade() {
		global $wpdb;
		if ( is_multisite() ) {
			$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );
			return;
		}
		delete_option( Store::VERSION_OPTION );
		add_option( Store::VERSION_OPTION, '1', '', false );

		$this->without_temporary_tables( array( Store::class, 'maybe_upgrade' ) );

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Store::VERSION_OPTION ) ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, wp_autoload_values_to_autoload() );
		$this->assertSame( Store::DB_VERSION, get_option( Store::VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_does_nothing_when_the_version_matches() {
		global $wpdb;
		Store::maybe_upgrade(); // On multisite, the first admin visit writes the site's copy.
		get_site_option( Store::VERSION_OPTION ); // Warm the cache, as a real admin request would have.
		$queries = $wpdb->num_queries;
		Store::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	/**
	 * SPEC §8, +0 queries on admin screens (#69): on multisite each site keeps an autoloaded copy
	 * of the network's version, so a later admin request reads it from alloptions.
	 *
	 * @group ms-required
	 */
	public function test_on_multisite_a_second_admin_check_runs_no_query() {
		global $wpdb;
		$this->skipWithoutMultisite();
		delete_option( Store::VERSION_OPTION );
		Store::maybe_upgrade();
		$this->assertSame( Store::DB_VERSION, get_option( Store::VERSION_OPTION ) );

		// A fresh request: an empty cache, then core's autoloaded options.
		wp_cache_flush();
		wp_load_alloptions();
		$queries = $wpdb->num_queries;
		Store::maybe_upgrade();
		$this->assertSame( 0, $wpdb->num_queries - $queries );
	}

	/**
	 * Multisite (#69): the network option stays the source of truth; a site behind it installs,
	 * then keeps its copy.
	 *
	 * @group ms-required
	 */
	public function test_on_multisite_a_site_behind_the_network_installs_then_writes_its_copy() {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		$this->drop_table();
		update_site_option( Store::VERSION_OPTION, '1' );

		switch_to_blog( $site );
		$this->without_temporary_tables( array( Store::class, 'maybe_upgrade' ) );
		$copy = get_option( Store::VERSION_OPTION );
		restore_current_blog();

		$this->assertTrue( Store::exists() );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );
		$this->assertSame( Store::DB_VERSION, $copy );
		$this->assertFalse( get_option( Store::VERSION_OPTION ), 'Only the visited site gets a copy.' );
	}

	/**
	 * Multisite (#69): no copy without the table, so the next admin request tries again.
	 *
	 * @group ms-required
	 */
	public function test_on_multisite_a_failed_install_writes_no_site_copy() {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		update_site_option( Store::VERSION_OPTION, '1' );

		switch_to_blog( $site );
		$this->with_create_table_failing( array( Store::class, 'maybe_upgrade' ) );
		$copy = get_option( Store::VERSION_OPTION );
		restore_current_blog();

		$this->assertFalse( Store::exists() );
		$this->assertFalse( $copy );
		$this->assertSame( '1', get_site_option( Store::VERSION_OPTION ) );
	}

	public function test_install_returns_true_and_records_the_version_when_the_table_exists() {
		delete_site_option( Store::VERSION_OPTION );
		delete_option( Store::VERSION_OPTION );
		$installed = false;

		$this->without_temporary_tables(
			static function () use ( &$installed ) {
				$installed = Store::install();
			}
		);

		$this->assertTrue( $installed );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );
		$this->assertSame( '', Store::install_error() );
	}

	public function test_a_failed_install_returns_false_keeps_the_version_and_the_reason() {
		update_site_option( Store::VERSION_OPTION, '0' );
		$installed = true;

		ob_start();
		$this->with_create_table_failing(
			static function () use ( &$installed ) {
				$installed = Store::install();
			}
		);
		$this->assertSame( '', ob_get_clean(), 'install() never prints.' );

		$this->assertFalse( $installed );
		$this->assertFalse( Store::exists() );
		$this->assertSame( '0', get_site_option( Store::VERSION_OPTION ) );
		$this->assertStringContainsString( 'SQL syntax', Store::install_error() );
	}

	public function test_maybe_upgrade_tries_again_after_a_failed_install() {
		update_site_option( Store::VERSION_OPTION, '0' );
		$this->with_create_table_failing( array( Store::class, 'maybe_upgrade' ) );
		$this->assertFalse( Store::exists() );

		$this->without_temporary_tables( array( Store::class, 'maybe_upgrade' ) );

		$this->assertTrue( Store::exists() );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ) );
	}

	public function test_the_version_check_runs_on_admin_requests_only() {
		$this->assertSame( 10, has_action( 'admin_init', array( Store::class, 'maybe_upgrade' ) ) );
		foreach ( array( 'init', 'wp_loaded', 'wp', 'template_redirect', 'shutdown' ) as $hook ) {
			$this->assertFalse( has_action( $hook, array( Store::class, 'maybe_upgrade' ) ), $hook );
		}
	}

	public function test_a_front_end_request_touches_neither_the_table_nor_the_version() {
		$checked = 0;
		$count   = static function ( $value ) use ( &$checked ) {
			++$checked;
			return $value;
		};
		add_filter( 'pre_site_option_' . Store::VERSION_OPTION, $count );
		add_filter( 'pre_option_' . Store::VERSION_OPTION, $count );
		$ours = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$ours ) {
				if ( str_contains( $sql, 'perflog' ) ) {
					$ours[] = $sql;
				}
				return $sql;
			}
		);

		$this->go_to( home_url( '/' ) );

		$this->assertSame( array(), $ours );
		$this->assertSame( 0, $checked );
	}

	/**
	 * The table's definition as MySQL reports it.
	 */
	private function create_table_sql(): string {
		global $wpdb;
		return (string) $wpdb->get_var( 'SHOW CREATE TABLE ' . Store::table(), 1 ); // phpcs:ignore WordPress.DB
	}
}
