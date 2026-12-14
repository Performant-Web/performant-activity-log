<?php
/**
 * Base for the tests that use the events table.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;
use WP_UnitTestCase;

/**
 * Creates a real events table for each test and drops it afterwards. The WordPress test suite turns
 * CREATE TABLE into CREATE TEMPORARY TABLE, which SHOW TABLES can't see, so its query filters are
 * lifted around the DDL.
 */
abstract class StoreTestCase extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->without_temporary_tables( array( Store::class, 'install' ) );
	}

	public function tear_down() {
		// After the rollback: DROP TABLE commits, and the test's other writes must not be committed.
		// The rollback has removed the temporary-table filters already; don't add them back.
		parent::tear_down();
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Empty wpdb's per-request cache of table charsets, as at the start of a real request: earlier
	 * queries in the test run may have looked up our table already, which would hide a lookup.
	 */
	protected function forget_table_charsets(): void {
		global $wpdb;
		( function () {
			$this->table_charset = array();
			$this->col_meta      = array();
		} )->call( $wpdb );
	}

	/**
	 * Drop the events table for real.
	 */
	protected function drop_table(): void {
		global $wpdb;
		$this->without_temporary_tables(
			static function () use ( $wpdb ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
		);
	}

	/**
	 * Run a callback with the suite's temporary-table query filters lifted.
	 *
	 * @param callable $callback Callback.
	 */
	protected function without_temporary_tables( callable $callback ): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$callback();
		} finally {
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	/**
	 * Drop the table, then run a callback with our CREATE TABLE turned into invalid SQL, as when the
	 * database refuses it (no CREATE privilege, a full disk).
	 *
	 * @param callable $callback Callback.
	 */
	protected function with_create_table_failing( callable $callback ): void {
		$this->drop_table();
		$break = static function ( $sql ) {
			$create = 'CREATE TABLE ' . Store::table() . ' (';
			return str_starts_with( (string) $sql, $create ) ? $create . 'broken' : $sql;
		};
		add_filter( 'query', $break );
		try {
			$this->without_temporary_tables( $callback );
		} finally {
			remove_filter( 'query', $break );
		}
	}

	/**
	 * An event row with defaults.
	 *
	 * @param array<string, mixed> $overrides Columns to set.
	 * @return array<string, mixed>
	 */
	protected function event( array $overrides = array() ): array {
		return array_merge(
			array(
				'ts'          => '2026-12-01 10:00:00',
				'user_id'     => 1,
				'user_label'  => 'admin',
				'type'        => 'post',
				'action'      => 'updated',
				'object_type' => 'post',
				'object_id'   => '42',
				'summary'     => 'Updated “Hello world”',
				'data'        => array( 'title' => array( 'Hello', 'Hello world' ) ),
				'ip'          => '203.0.113.0',
				'ua_short'    => 'Firefox on Linux',
			),
			$overrides
		);
	}
}
