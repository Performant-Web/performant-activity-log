<?php
/**
 * Recorder: what it drops: the ignore list, the per-request cap, invalid events (SPEC §5.5, F6; issue #4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers the Recorder's rules for dropping events.
 */
class RecorderRulesTest extends RecorderTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Settings that are churn or our own writes.
	 *
	 * @return array<string, array{string}>
	 */
	public static function ignored_settings(): array {
		return array(
			'transient'        => array( '_transient_feed_abc' ),
			'site transient'   => array( '_site_transient_update_core' ),
			'cron'             => array( 'cron' ),
			'rewrite rules'    => array( 'rewrite_rules' ),
			'our own'          => array( 'perflog_db_version' ),
			'action scheduler' => array( 'action_scheduler_lock_async-request-runner' ),
			'lock'             => array( 'foo_lock' ),
			'last run'         => array( 'foo_last_run' ),
			'version'          => array( 'foo_version' ),
			'db version'       => array( 'foo_db_version' ),
			// WooCommerce's own background writes (#27).
			'wc admin'         => array( 'woocommerce_admin_notices' ),
			'wc admin, short'  => array( 'wc_admin_note_last_seen' ),
			'wc remote inbox'  => array( 'wc_remote_inbox_notifications_specs' ),
			'wc tracker'       => array( 'woocommerce_tracker_ua' ),
			'wc suggestions'   => array( 'woocommerce_marketplace_suggestions' ),
			// Core's Plugins-screen bookkeeping (#116).
			'recently active'  => array( 'recently_activated' ),
			'wc version'       => array( 'woocommerce_version' ),
			'wc db version'    => array( 'woocommerce_db_version' ),
			// Action Scheduler's check, written on a fresh site's first admin visit (#105).
			'as comment logs'  => array( 'as_has_wp_comment_logs' ),
			// Widgets are recorded as `widget` events (F10).
			'sidebar widgets'  => array( 'sidebars_widgets' ),
			'block widgets'    => array( 'widget_block' ),
			'text widgets'     => array( 'widget_text' ),
		);
	}

	/**
	 * The default ignore rule drops each churn setting.
	 *
	 * @dataProvider ignored_settings
	 *
	 * @param string $name Option name.
	 */
	public function test_the_default_rule_drops_churn_settings( string $name ) {
		perflog_record( $this->setting( $name ) );
		Recorder::flush();

		$this->assertSame( 0, Store::query()['total'] );
	}

	public function test_the_default_rule_keeps_other_settings_and_other_types() {
		perflog_record( $this->setting( 'blogname' ) );
		perflog_record( $this->setting( 'recently_activated_x' ) );
		perflog_record( $this->recordable( 'Content', array( 'object_id' => '_transient_lookalike' ) ) );
		Recorder::flush();

		$this->assertSame( 3, Store::query()['total'] );
	}

	public function test_near_misses_of_the_admin_visit_churn_are_recorded() {
		perflog_record( $this->setting( 'as_has_wp_comment_logs_count' ) );
		perflog_record( $this->setting( 'my_as_has_wp_comment_logs' ) );
		Recorder::flush();

		$this->assertSame( 2, Store::query()['total'] );
	}

	public function test_perflog_ignore_can_drop_any_event_and_sees_it_masked() {
		$seen = array();
		add_filter(
			'perflog_ignore',
			static function ( $ignore, $event ) use ( &$seen ) {
				$seen = $event;
				return true;
			},
			10,
			2
		);
		perflog_record( $this->recordable( 'Saved', array( 'data' => array( 'password' => 'hunter2' ) ) ) );

		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
		$this->assertSame( array( 'password' => '[masked]' ), $seen['data'] );
		$this->assertSame( '203.0.113.7', $seen['ip'] );
	}

	public function test_perflog_ignore_can_let_an_ignored_event_through() {
		add_filter( 'perflog_ignore', '__return_false' );
		perflog_record( $this->setting( '_transient_feed_abc' ) );
		Recorder::flush();

		$this->assertSame( 1, Store::query()['total'] );
	}

	public function test_perflog_ignore_can_let_woocommerce_churn_through() {
		add_filter( 'perflog_ignore', '__return_false' );
		perflog_record( $this->setting( 'woocommerce_marketplace_suggestions' ) );
		Recorder::flush();

		$this->assertSame( 1, Store::query()['total'] );
	}

	public function test_woocommerce_settings_are_not_churn() {
		perflog_record( $this->setting( 'woocommerce_store_city' ) );
		perflog_record( $this->setting( 'woocommerce_currency' ) );
		Recorder::flush();

		$this->assertSame( 2, Store::query()['total'] );
	}

	public function test_the_ignored_settings_list_drops_matching_settings_on_top_of_the_default_rule() {
		Settings::update( array( 'ignored_options' => "my_cache_*\nexact.name" ) );

		foreach ( array( 'my_cache_x', 'my_cache_', 'exact.name', '_transient_feed_abc', 'my_other', 'exact_name', 'x_my_cache_y' ) as $name ) {
			perflog_record( $this->setting( $name ) );
		}

		$this->assertSame( array( 'x_my_cache_y', 'exact_name', 'my_other' ), array_column( $this->flushed_rows(), 'object_id' ) );
	}

	public function test_the_ignored_settings_list_applies_to_woocommerce_settings_changes() {
		Settings::update( array( 'ignored_options' => 'woocommerce_store_*' ) );
		$woo = array(
			'type'      => 'woocommerce',
			'action'    => 'settings_changed',
			'object_id' => 'woocommerce_store_city',
			'summary'   => 'Changed WooCommerce setting woocommerce_store_city',
		);
		perflog_record( $woo );
		perflog_record( array_merge( $woo, array( 'object_id' => 'woocommerce_currency' ) ) );
		// Other event types are not matched against the list (filter only).
		perflog_record( $this->recordable( 'Content', array( 'object_id' => 'woocommerce_store_x' ) ) );

		$this->assertSame( array( 'woocommerce_store_x', 'woocommerce_currency' ), array_column( $this->flushed_rows(), 'object_id' ) );
	}

	public function test_perflog_ignore_can_keep_a_setting_the_list_would_drop() {
		Settings::update( array( 'ignored_options' => 'my_cache_*' ) );
		add_filter( 'perflog_ignore', '__return_false' );
		perflog_record( $this->setting( 'my_cache_x' ) );

		$this->assertCount( 1, $this->flushed_rows() );
	}

	public function test_a_real_option_change_on_the_list_records_nothing_unless_the_filter_keeps_it() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'ignored_options' => 'my_cache_*' ) );
		$this->forget_buffer();

		update_option( 'my_cache_x', 'one' );
		update_option( 'my_other', 'one' );
		$this->assertSame( array( 'my_other' ), array_column( $this->flushed_rows(), 'object_id' ) );

		add_filter( 'perflog_ignore', '__return_false' );
		update_option( 'my_cache_x', 'two' );
		$this->assertSame( 'my_cache_x', $this->flushed_rows()[0]['object_id'] );
	}

	public function test_saving_the_ignored_settings_is_not_itself_logged() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();

		Settings::update( array( 'ignored_options' => 'my_cache_*' ) );
		Settings::update( array( 'ignored_options' => "my_cache_*\nother_*" ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_events_past_the_cap_are_counted_in_one_overflow_event() {
		for ( $i = 1; $i <= Recorder::MAX_EVENTS + 5; $i++ ) {
			perflog_record( $this->recordable( "Event {$i}" ) );
		}
		Recorder::flush();

		$this->assertSame( Recorder::MAX_EVENTS + 1, Store::query()['total'] );
		$this->assertSame( 1, Store::query( array( 'search' => 'Event 100' ) )['total'] );
		$this->assertSame( 0, Store::query( array( 'search' => 'Event 101' ) )['total'] );

		$overflow = Store::query( array( 'type' => 'system' ) )['rows'];
		$this->assertCount( 1, $overflow );
		$this->assertSame( 'overflow', $overflow[0]['action'] );
		$this->assertSame( '5 more events in this request were not recorded.', $overflow[0]['summary'] );
		$this->assertSame( array( 'not_recorded' => 5 ), $overflow[0]['data'] );
	}

	/**
	 * Events the recorder must drop.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalid_events(): array {
		$valid = array(
			'type'    => 'content',
			'action'  => 'updated',
			'summary' => 'Updated a post',
		);
		return array(
			'no type'           => array( array_diff_key( $valid, array( 'type' => 1 ) ) ),
			'no action'         => array( array_diff_key( $valid, array( 'action' => 1 ) ) ),
			'no summary'        => array( array_diff_key( $valid, array( 'summary' => 1 ) ) ),
			'blank summary'     => array( array_merge( $valid, array( 'summary' => '  ' ) ) ),
			'upper-case type'   => array( array_merge( $valid, array( 'type' => 'Content' ) ) ),
			'type with a space' => array( array_merge( $valid, array( 'type' => 'my type' ) ) ),
			'action too long'   => array( array_merge( $valid, array( 'action' => str_repeat( 'a', 41 ) ) ) ),
			'type not a string' => array( array_merge( $valid, array( 'type' => 5 ) ) ),
			'data not an array' => array( array_merge( $valid, array( 'data' => 'text' ) ) ),
		);
	}

	/**
	 * Each invalid event is dropped, with a notice for developers.
	 *
	 * @dataProvider invalid_events
	 *
	 * @param array<string, mixed> $event The event.
	 */
	public function test_an_invalid_event_is_dropped( array $event ) {
		$this->setExpectedIncorrectUsage( 'perflog_record' );
		perflog_record( $event );

		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
	}

	public function test_type_and_action_may_be_any_slug_up_to_40_characters() {
		perflog_record(
			$this->recordable(
				'Custom',
				array(
					'type'   => 'my-plugin_2',
					'action' => str_repeat( 'a', 40 ),
				)
			)
		);
		Recorder::flush();

		$this->assertSame( 'my-plugin_2', Store::query()['rows'][0]['type'] );
	}

	public function test_the_summary_is_stored_as_plain_text() {
		$row = $this->record_one( $this->recordable( "Updated <b>Hello</b>\n<script>alert(1)</script>world" ) );

		$this->assertSame( 'Updated Hello world', $row['summary'] );
	}
}
