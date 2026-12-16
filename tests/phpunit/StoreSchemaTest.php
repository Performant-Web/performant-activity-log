<?php
/**
 * StoreSchema: the table's creation and the admin-only version check.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreSchema;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers StoreSchema.
 */
class StoreSchemaTest extends StoreTestCase {

	public function test_install_creates_the_table_with_its_four_indexes() {
		global $wpdb;
		$this->assertTrue( Store::exists() );
		$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );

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
		$this->without_temporary_tables( array( StoreSchema::class, 'install' ) );
		$this->assertSame( $before, $this->create_table_sql() );
	}

	public function test_maybe_upgrade_installs_when_the_version_differs() {
		$this->drop_table();
		update_site_option( StoreSchema::VERSION_OPTION, '0' );

		$this->without_temporary_tables( array( StoreSchema::class, 'maybe_upgrade' ) );

		$this->assertTrue( Store::exists() );
		$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );
	}

	/**
	 * SPEC §8, +0 queries on admin screens other than ours (#40): on a single site the version is
	 * autoloaded, so admin_init's check reads it from memory. 0.1.0 stored it without autoload;
	 * the version bump makes maybe_upgrade() write it again, autoloaded.
	 */
	public function test_the_version_is_autoloaded_on_a_single_site_after_an_upgrade() {
		global $wpdb;
		if ( is_multisite() ) {
			$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );
			return;
		}
		delete_option( StoreSchema::VERSION_OPTION );
		add_option( StoreSchema::VERSION_OPTION, '1', '', false );

		$this->without_temporary_tables( array( StoreSchema::class, 'maybe_upgrade' ) );

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", StoreSchema::VERSION_OPTION ) ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, wp_autoload_values_to_autoload() );
		$this->assertSame( StoreSchema::DB_VERSION, get_option( StoreSchema::VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_does_nothing_when_the_version_matches() {
		global $wpdb;
		StoreSchema::maybe_upgrade(); // On multisite, the first admin visit writes the site's copy.
		get_site_option( StoreSchema::VERSION_OPTION ); // Warm the cache, as a real admin request would have.
		$queries = $wpdb->num_queries;
		StoreSchema::maybe_upgrade();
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
		delete_option( StoreSchema::VERSION_OPTION );
		StoreSchema::maybe_upgrade();
		$this->assertSame( StoreSchema::DB_VERSION, get_option( StoreSchema::VERSION_OPTION ) );

		// A fresh request: an empty cache, then core's autoloaded options.
		wp_cache_flush();
		wp_load_alloptions();
		$queries = $wpdb->num_queries;
		StoreSchema::maybe_upgrade();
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
		update_site_option( StoreSchema::VERSION_OPTION, '1' );

		switch_to_blog( $site );
		$this->without_temporary_tables( array( StoreSchema::class, 'maybe_upgrade' ) );
		$copy = get_option( StoreSchema::VERSION_OPTION );
		restore_current_blog();

		$this->assertTrue( Store::exists() );
		$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );
		$this->assertSame( StoreSchema::DB_VERSION, $copy );
		$this->assertFalse( get_option( StoreSchema::VERSION_OPTION ), 'Only the visited site gets a copy.' );
	}

	/**
	 * Multisite (#69): no copy without the table, so the next admin request tries again.
	 *
	 * @group ms-required
	 */
	public function test_on_multisite_a_failed_install_writes_no_site_copy() {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		update_site_option( StoreSchema::VERSION_OPTION, '1' );

		switch_to_blog( $site );
		$this->with_create_table_failing( array( StoreSchema::class, 'maybe_upgrade' ) );
		$copy = get_option( StoreSchema::VERSION_OPTION );
		restore_current_blog();

		$this->assertFalse( Store::exists() );
		$this->assertFalse( $copy );
		$this->assertSame( '1', get_site_option( StoreSchema::VERSION_OPTION ) );
	}

	public function test_install_returns_true_and_records_the_version_when_the_table_exists() {
		delete_site_option( StoreSchema::VERSION_OPTION );
		delete_option( StoreSchema::VERSION_OPTION );
		$installed = false;

		$this->without_temporary_tables(
			static function () use ( &$installed ) {
				$installed = StoreSchema::install();
			}
		);

		$this->assertTrue( $installed );
		$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );
		$this->assertSame( '', StoreSchema::install_error() );
	}

	public function test_a_failed_install_returns_false_keeps_the_version_and_the_reason() {
		update_site_option( StoreSchema::VERSION_OPTION, '0' );
		$installed = true;

		ob_start();
		$this->with_create_table_failing(
			static function () use ( &$installed ) {
				$installed = StoreSchema::install();
			}
		);
		$this->assertSame( '', ob_get_clean(), 'install() never prints.' );

		$this->assertFalse( $installed );
		$this->assertFalse( Store::exists() );
		$this->assertSame( '0', get_site_option( StoreSchema::VERSION_OPTION ) );
		$this->assertStringContainsString( 'SQL syntax', StoreSchema::install_error() );
	}

	public function test_maybe_upgrade_tries_again_after_a_failed_install() {
		update_site_option( StoreSchema::VERSION_OPTION, '0' );
		$this->with_create_table_failing( array( StoreSchema::class, 'maybe_upgrade' ) );
		$this->assertFalse( Store::exists() );

		$this->without_temporary_tables( array( StoreSchema::class, 'maybe_upgrade' ) );

		$this->assertTrue( Store::exists() );
		$this->assertSame( StoreSchema::DB_VERSION, get_site_option( StoreSchema::VERSION_OPTION ) );
	}

	public function test_the_version_check_runs_on_admin_requests_only() {
		$this->assertSame( 10, has_action( 'admin_init', array( StoreSchema::class, 'maybe_upgrade' ) ) );
		foreach ( array( 'init', 'wp_loaded', 'wp', 'template_redirect', 'shutdown' ) as $hook ) {
			$this->assertFalse( has_action( $hook, array( StoreSchema::class, 'maybe_upgrade' ) ), $hook );
		}
	}

	public function test_a_front_end_request_touches_neither_the_table_nor_the_version() {
		$checked = 0;
		$count   = static function ( $value ) use ( &$checked ) {
			++$checked;
			return $value;
		};
		add_filter( 'pre_site_option_' . StoreSchema::VERSION_OPTION, $count );
		add_filter( 'pre_option_' . StoreSchema::VERSION_OPTION, $count );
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
