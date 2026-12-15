<?php
/**
 * The Dashboard's "Recent activity" widget (#31): off by default, the five newest events when on.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\DashboardWidget;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\DashboardWidget and Store::recent().
 */
class DashboardWidgetTest extends StoreTestCase {

	/**
	 * The widget under test.
	 *
	 * @var DashboardWidget
	 */
	private DashboardWidget $widget;

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'dashboard' );
		$this->widget = new DashboardWidget();
		$admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with no widgets.
	}

	public function tear_down() {
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- leave no widgets behind.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_it_is_off_by_default(): void {
		$this->assertSame( 0, Settings::get( 'dashboard_widget' ) );
	}

	public function test_off_registers_nothing_and_queries_nothing_of_ours(): void {
		global $wpdb;
		$ours   = array();
		$watch  = static function ( $sql ) use ( &$ours ) {
			if ( false !== strpos( (string) $sql, Store::table() ) ) {
				$ours[] = $sql;
			}
			return $sql;
		};
		$before = $wpdb->num_queries;
		add_filter( 'query', $watch );
		$this->widget->register();
		remove_filter( 'query', $watch );

		$this->assertFalse( $this->registered() );
		$this->assertSame( array(), $ours, 'No query against the events table.' );
		if ( ! is_multisite() ) {
			// The setting is autoloaded on a single site: +0 queries on the Dashboard (SPEC §8).
			$this->assertSame( 0, $wpdb->num_queries - $before );
		}
	}

	public function test_on_an_administrator_sees_the_five_newest_events_in_one_query(): void {
		Settings::update( array( 'dashboard_widget' => '1' ) );
		$this->seed( 7 );
		$this->widget->register();
		$this->assertTrue( $this->registered() );

		// A real request has loaded the autoloaded options at boot; the test suite may have flushed them.
		wp_load_alloptions();
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $watch );
		$html = $this->render();
		remove_filter( 'query', $watch );
		$this->assertCount( 1, $queries, 'One query, the five rows: ' . implode( ' | ', $queries ) );

		$this->assertSame( 5, substr_count( $html, '<li' ) );
		foreach ( array( 'Event 7', 'Event 6', 'Event 5', 'Event 4', 'Event 3' ) as $summary ) {
			$this->assertStringContainsString( $summary, $html );
		}
		$this->assertStringNotContainsString( 'Event 2<', $html );
		$this->assertLessThan( strpos( $html, 'Event 6' ), strpos( $html, 'Event 7' ), 'Newest first.' );
		$this->assertStringContainsString( 'Ann', $html );
		$this->assertStringContainsString( 'View the full log', $html );
		$this->assertStringContainsString( 'tools.php?page=perflog', $html );
	}

	public function test_a_user_without_the_capability_does_not_get_it(): void {
		Settings::update( array( 'dashboard_widget' => '1' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->widget->register();
		$this->assertFalse( $this->registered() );
	}

	public function test_the_capability_filter_applies(): void {
		Settings::update( array( 'dashboard_widget' => '1' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$capability = static fn() => 'edit_posts';
		add_filter( 'perflog_view_capability', $capability );
		$this->widget->register();
		remove_filter( 'perflog_view_capability', $capability );
		$this->assertTrue( $this->registered() );
	}

	public function test_a_script_summary_is_escaped(): void {
		Store::insert_many(
			array(
				$this->minute_event( 1, '<script>alert(1)</script>' ),
			)
		);
		$html = $this->render();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_no_events_says_so(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'Nothing logged yet.', $html );
		$this->assertStringNotContainsString( '<li', $html );
	}

	public function test_a_missing_table_shows_the_message_and_link_only(): void {
		$this->drop_table();
		$html = $this->render();
		$this->assertStringContainsString( 'The log table is missing.', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ), 'One link.' );
		$this->assertStringContainsString( 'tools.php?page=perflog', $html );
		$this->assertStringNotContainsString( 'View the full log', $html );
		$this->assertStringNotContainsString( 'Nothing logged yet.', $html );
	}

	public function test_recent_returns_rows_only_newest_first(): void {
		$this->seed( 3 );
		$rows = Store::recent( 2 );
		$this->assertIsArray( $rows );
		$this->assertSame( array( 'Event 3', 'Event 2' ), array_column( $rows, 'summary' ) );
		$this->assertIsArray( $rows[0]['data'] );
	}

	public function test_recent_is_null_without_the_table(): void {
		$this->drop_table();
		$this->assertNull( Store::recent( 5 ) );
	}

	public function test_the_setting_saves_and_a_bad_value_is_refused(): void {
		$this->assertSame( array(), Settings::update( array( 'dashboard_widget' => '1' ) ) );
		$this->assertSame( 1, Settings::get( 'dashboard_widget' ) );
		$this->assertArrayHasKey( 'dashboard_widget', Settings::update( array( 'dashboard_widget' => '2' ) ) );
		$this->assertSame( 1, Settings::get( 'dashboard_widget' ) );
		$this->assertSame( array(), Settings::update( array( 'dashboard_widget' => '0' ) ) );
		$this->assertSame( 0, Settings::get( 'dashboard_widget' ) );
	}

	/**
	 * Whether our widget is registered on the Dashboard.
	 */
	private function registered(): bool {
		global $wp_meta_boxes;
		return isset( $wp_meta_boxes['dashboard']['normal']['core'][ DashboardWidget::ID ] );
	}

	/**
	 * The widget's HTML.
	 */
	private function render(): string {
		ob_start();
		$this->widget->render();
		return (string) ob_get_clean();
	}

	/**
	 * Write events "Event 1" … "Event $count", one minute apart, the last the newest.
	 *
	 * @param int $count Events.
	 */
	private function seed( int $count ): void {
		$events = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$events[] = $this->minute_event( $i, 'Event ' . $i );
		}
		Store::insert_many( $events );
	}

	/**
	 * One event, $minute minutes after a fixed start.
	 *
	 * @param int    $minute  Minutes after the start.
	 * @param string $summary Summary.
	 * @return array<string, mixed>
	 */
	private function minute_event( int $minute, string $summary ): array {
		return $this->event(
			array(
				'ts'         => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 00:00:00 UTC' ) + 60 * $minute ),
				'user_label' => 'Ann',
				'object_id'  => (string) $minute,
				'summary'    => $summary,
			)
		);
	}
}
