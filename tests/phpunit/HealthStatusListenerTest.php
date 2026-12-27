<?php
/**
 * Listeners\HealthStatus: Site Health status changes (F14; issue #311).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Listeners\HealthStatus;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short fixtures read better on one line.

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\HealthStatus.
 */
class HealthStatusListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		$this->forget_buffer();
		// Core's own weekly check would add its real results to ours.
		remove_all_actions( 'wp_site_health_scheduled_check' );
		$wpdb = $GLOBALS['wpdb'];
		$wpdb->query( 'DELETE FROM ' . Store::table() . " WHERE type = 'site_health'" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * One weekly check with these results (slug => status), then shutdown and the flush.
	 *
	 * @param array<string, string> $statuses Results.
	 * @param bool                  $weekly   Whether it runs inside the weekly check.
	 * @return array<int, array<string, mixed>> The site_health rows written, oldest first.
	 */
	private function run_check( array $statuses, bool $weekly = true ): array {
		$listener = new HealthStatus();
		remove_all_filters( 'site_status_test_result' );
		$listener->hook();
		$apply = static function () use ( $statuses ) {
			foreach ( $statuses as $test => $status ) {
				$result = apply_filters( 'site_status_test_result', array( 'test' => $test, 'status' => $status, 'label' => '<b>Label ' . $test . '</b>' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
				self::assertSame( $status, $result['status'] );
			}
		};
		if ( $weekly ) {
			add_action( 'wp_site_health_scheduled_check', $apply );
			do_action( 'wp_site_health_scheduled_check' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			remove_action( 'wp_site_health_scheduled_check', $apply );
		} else {
			$apply();
		}
		$before = $this->max_id();
		$listener->record();
		Recorder::flush();
		return $this->rows_above( $before );
	}

	private function max_id(): int {
		return (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM ' . Store::table() ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The site_health rows above an ID, oldest first.
	 *
	 * @param int $id Highest ID before.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_above( int $id ): array {
		$rows = array_filter( Store::query( array( 'type' => 'site_health' ) )['rows'], fn( $row ) => (int) $row['id'] > $id );
		return array_values( array_reverse( $rows ) );
	}

	public function test_a_fresh_log_gets_one_checked_row() {
		$rows = $this->run_check( array( 'php_version' => 'good', 'https_status' => 'critical' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'checked', $rows[0]['action'] );
		$this->assertSame( array( 'https_status' => 'critical', 'php_version' => 'good' ), $rows[0]['data']['tests'] );
		$this->assertSame( 'Site Health: first status recorded for 2 tests', $rows[0]['summary'] );
	}

	public function test_a_changed_status_is_one_row_and_a_repeat_is_none() {
		$this->run_check( array( 'php_version' => 'good', 'https_status' => 'critical' ) );
		$rows = $this->run_check( array( 'php_version' => 'critical', 'https_status' => 'critical' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'status_changed', $rows[0]['action'] );
		$this->assertSame( 'php_version', $rows[0]['object_id'] );
		$this->assertSame( 'good', $rows[0]['data']['old'] );
		$this->assertSame( 'critical', $rows[0]['data']['new'] );
		$this->assertSame( 'Label php_version', $rows[0]['data']['label'] );
		$this->assertSame( array(), $this->run_check( array( 'php_version' => 'critical', 'https_status' => 'critical' ) ) );
	}

	public function test_the_newest_row_naming_the_test_wins() {
		$this->run_check( array( 'php_version' => 'good' ) );
		$this->run_check( array( 'php_version' => 'critical' ) );
		$this->assertSame( array(), $this->run_check( array( 'php_version' => 'critical' ) ) );
		$rows = $this->run_check( array( 'php_version' => 'good' ) );
		$this->assertSame( 'critical', $rows[0]['data']['old'] );
	}

	public function test_a_pruned_baseline_gets_one_checked_row() {
		$this->run_check( array( 'php_version' => 'good', 'https_status' => 'good', 'rest_availability' => 'good' ) );
		$GLOBALS['wpdb']->query( 'DELETE FROM ' . Store::table() . " WHERE type = 'site_health'" ); // phpcs:ignore WordPress.DB
		$rows = $this->run_check( array( 'php_version' => 'critical', 'https_status' => 'good' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'checked', $rows[0]['action'] );
		$this->assertSame( array( 'https_status' => 'good', 'php_version' => 'critical' ), $rows[0]['data']['tests'] );
	}

	public function test_a_run_outside_the_weekly_check_records_nothing_and_queries_nothing() {
		global $wpdb;
		$listener = new HealthStatus();
		$listener->hook();
		$queries = $wpdb->num_queries;
		$result  = apply_filters( 'site_status_test_result', array( 'test' => 'php_version', 'status' => 'good', 'label' => 'PHP' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
		$this->assertSame( 'good', $result['status'] );
		$this->assertFalse( has_action( 'shutdown', array( $listener, 'record' ) ) );
		$listener->record();
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	public function test_bad_results_are_skipped_and_returned_unchanged() {
		$listener = new HealthStatus();
		$listener->hook();
		$bad = array(
			array( 'status' => 'good' ),
			array( 'test' => '', 'status' => 'good' ),
			array( 'test' => 'x', 'status' => 'unknown' ),
		);
		add_action(
			'wp_site_health_scheduled_check',
			function () use ( $bad ) {
				foreach ( $bad as $result ) {
					$this->assertSame( $result, apply_filters( 'site_status_test_result', $result ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
				}
			}
		);
		do_action( 'wp_site_health_scheduled_check' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertFalse( has_action( 'shutdown', array( $listener, 'record' ) ) );
	}

	public function test_a_missing_table_prints_and_writes_nothing() {
		global $wpdb;
		$table = Store::table();
		$wpdb->query( "ALTER TABLE {$table} RENAME TO {$table}_gone" ); // phpcs:ignore WordPress.DB
		try {
			ob_start();
			$this->run_check_without_reading();
			$this->assertSame( '', ob_get_clean() );
		} finally {
			$wpdb->query( "ALTER TABLE {$table}_gone RENAME TO {$table}" ); // phpcs:ignore WordPress.DB
		}
		$this->assertTrue( true );
	}

	private function run_check_without_reading(): void {
		$listener = new HealthStatus();
		$listener->hook();
		add_action(
			'wp_site_health_scheduled_check',
			static function () {
				apply_filters( 'site_status_test_result', array( 'test' => 'a', 'status' => 'good', 'label' => 'A' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
			}
		);
		do_action( 'wp_site_health_scheduled_check' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$listener->record();
		Recorder::flush();
	}

	public function test_hooking_runs_no_query() {
		global $wpdb;
		$queries = $wpdb->num_queries;
		( new HealthStatus() )->hook();
		$this->assertSame( $queries, $wpdb->num_queries );
	}
}
