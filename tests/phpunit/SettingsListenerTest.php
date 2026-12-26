<?php
/**
 * Listeners\Settings: option changes as `setting` events, with masked values (F1; issue #15).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks, fired as core does.

use Performant\ActivityLog\Listeners\Settings;
use Performant\ActivityLog\Masker;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Settings through the real option functions.
 */
class SettingsListenerTest extends RecorderTestCase {

	/** The hooks the listener uses. */
	private const HOOKS = array( 'added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option', 'activate_plugin', 'activated_plugin' );

	/**
	 * Whether Plugin::boot() hooked a Settings listener, seen before set_up() replaced it.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	public function set_up() {
		parent::set_up();
		$this->booted = $this->is_hooked();
		// A fresh listener alone on its hooks; WP_UnitTestCase restores the hooks after each test.
		foreach ( self::HOOKS as $hook ) {
			remove_all_actions( $hook );
		}
		( new Settings() )->hook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// A user's action: saving a form (#116). Tests of other requests set their own.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->forget_buffer();
	}

	public function tear_down() {
		Settings::restoring( null );
		unset( $_SERVER['REQUEST_METHOD'], $_GET['_wpnonce'], $_REQUEST['action'] );
		remove_all_filters( 'wp_doing_ajax' );
		parent::tear_down();
	}

	public function test_plugin_boot_hooks_the_listener() {
		$this->assertTrue( $this->booted );
	}

	public function test_changing_the_site_title_records_one_event_with_both_titles() {
		update_option( 'blogname', 'Old title' );
		$this->forget_buffer();

		update_option( 'blogname', 'New title' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'setting', 'updated', 'option', 'blogname' ), array( $rows[0]['type'], $rows[0]['action'], $rows[0]['object_type'], $rows[0]['object_id'] ) );
		$this->assertSame( 'Changed setting blogname', $rows[0]['summary'] );
		$this->assertSame(
			array(
				'old' => 'Old title',
				'new' => 'New title',
			),
			$rows[0]['data']
		);
	}

	public function test_a_key_shaped_new_value_is_masked_whatever_the_name() {
		update_option( 'my_plugin_mode', 'a' );
		$this->forget_buffer();

		update_option( 'my_plugin_mode', str_repeat( 'a1b2c3d4e5', 4 ) );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame(
			array(
				'old' => 'a',
				'new' => Masker::MASK,
			),
			$rows[0]['data']
		);
	}

	public function test_a_key_shaped_string_inside_an_array_is_masked_and_siblings_kept() {
		update_option( 'my_plugin_mode', array( 'mode' => 'a' ) );
		$this->forget_buffer();

		update_option(
			'my_plugin_mode',
			array(
				'mode'  => 'b',
				'other' => str_repeat( 'a1b2c3d4e5', 4 ),
			)
		);
		$rows = $this->flushed_rows();

		$this->assertSame(
			array(
				'mode'  => 'b',
				'other' => Masker::MASK,
			),
			$rows[0]['data']['new']
		);
	}

	public function test_changing_one_key_to_another_records_nothing() {
		update_option( 'my_plugin_mode', str_repeat( 'a1b2c3d4e5', 4 ) );
		$this->forget_buffer();

		update_option( 'my_plugin_mode', str_repeat( 'f6e5d4c3b2', 4 ) );

		$this->assertCount( 0, $this->flushed_rows() );
	}

	public function test_a_sensitive_name_still_masks_both_sides() {
		update_option( 'my_plugin_api_key', 'old' );
		$this->forget_buffer();

		update_option( 'my_plugin_api_key', 'new' );
		$rows = $this->flushed_rows();

		$this->assertSame(
			array(
				'old' => Masker::MASK,
				'new' => Masker::MASK,
			),
			$rows[0]['data']
		);
	}

	public function test_adding_and_deleting_an_option_records_added_and_deleted() {
		add_option( 'perflog_test_lookalike_not', 'x' ); // Ignored: our own prefix.
		add_option( 'my_plugin_mode', 'live' );
		delete_option( 'my_plugin_mode' );
		$rows = $this->flushed_rows();

		$this->assertSame( array( 'deleted', 'added' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'Added setting my_plugin_mode', $rows[1]['summary'] );
		$this->assertSame( array( 'new' => 'live' ), $rows[1]['data'] );
		$this->assertSame( 'Deleted setting my_plugin_mode', $rows[0]['summary'] );
	}

	public function test_a_gateway_secret_never_reaches_the_table() {
		global $wpdb;
		update_option( 'my_gateway', array( 'mode' => 'test' ) );
		$this->forget_buffer();

		update_option(
			'my_gateway',
			array(
				'mode'       => 'live',
				'secret_key' => 'sk_live_abc',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertSame( 'live', $rows[0]['data']['new']['mode'] );
		$this->assertSame( Masker::MASK, $rows[0]['data']['new']['secret_key'] );
		$raw = $wpdb->get_col( 'SELECT data FROM ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertStringNotContainsString( 'sk_live_abc', implode( "\n", $raw ) );
	}

	public function test_a_sensitive_option_name_is_masked_on_both_sides() {
		update_option( 'mailserver_pass', 'old-secret' );
		$this->forget_buffer();

		update_option( 'mailserver_pass', 'new-secret' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame(
			array(
				'old' => Masker::MASK,
				'new' => Masker::MASK,
			),
			$rows[0]['data']
		);
	}

	public function test_only_record_these_settings_narrows_setting_events() {
		\Performant\ActivityLog\Settings::update( array( 'recorded_options' => 'blogname' ) );
		$this->forget_buffer();

		update_option( 'blogdescription', 'Other' );
		update_option( 'blogname', 'Listed' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'blogname', $rows[0]['object_id'] );
	}

	public function test_a_name_on_both_lists_records_nothing() {
		\Performant\ActivityLog\Settings::update(
			array(
				'recorded_options' => 'blogname',
				'ignored_options'  => 'blogname',
			)
		);
		$this->forget_buffer();

		update_option( 'blogname', 'Both lists' );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_churn_options_and_unchanged_values_record_nothing() {
		set_transient( 'perflog_test_transient', 'a' );
		update_option( 'cron', array( 'version' => 2 ) );
		update_option( 'rewrite_rules', array( 'a' => 'b' ) );
		foreach ( array( 'foo_lock', 'foo_last_run', 'foo_version', 'foo_db_version' ) as $name ) {
			update_option( $name, (string) wp_rand() );
		}
		update_option( 'blogname', get_option( 'blogname' ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_change_hidden_entirely_by_masking_records_nothing() {
		update_option( 'my_gateway', array( 'secret_key' => 'a' ) );
		$this->forget_buffer();

		update_option( 'my_gateway', array( 'secret_key' => 'b' ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_value_over_64_kb_is_stored_as_its_hash_and_size() {
		$value = str_repeat( 'z', 100 * 1024 );
		update_option( 'my_big_option', 'small' );
		$this->forget_buffer();

		update_option( 'my_big_option', $value );
		$rows = $this->flushed_rows();
		$json = (string) wp_json_encode( $value );

		$this->assertSame( 'small', $rows[0]['data']['old'] );
		$this->assertSame(
			array(
				'sha256'    => hash( 'sha256', $json ),
				'bytes'     => strlen( $json ),
				'truncated' => true,
			),
			$rows[0]['data']['new']
		);
	}

	public function test_a_front_end_request_without_a_user_records_nothing_and_an_administrator_saving_does() {
		$admin = get_current_user_id();
		wp_set_current_user( 0 );
		update_option( 'my_plugin_mode', 'visitor' );
		$this->assertSame( array(), $this->flushed_rows() );

		wp_set_current_user( $admin );
		update_option( 'my_plugin_mode', 'admin' );
		$this->assertCount( 1, $this->flushed_rows() );
	}

	/**
	 * A plain page load (an admin screen, a front-end page while logged in) is no one's action (#116).
	 *
	 * @dataProvider page_loads
	 *
	 * @param string $method The request method.
	 */
	public function test_an_administrator_loading_a_page_records_nothing( string $method ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		update_option( 'elementor_plugins_page_assets_data', array( 'x' => 1 ) );
		update_option( 'litespeed.gui._summary', array( 'y' => 2 ) );
		delete_option( 'my_plugin_mode' );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	/**
	 * The page loads that record nothing.
	 *
	 * @return array<string, array{string}>
	 */
	public static function page_loads(): array {
		return array(
			'GET'  => array( 'GET' ),
			'HEAD' => array( 'HEAD' ),
		);
	}

	public function test_an_action_link_with_a_nonce_records_one_event() {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET['_wpnonce']          = 'abc123';
		update_option( 'template', 'twentytwentyfive-child' );

		$rows = $this->flushed_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'setting', 'template' ), array( $rows[0]['type'], $rows[0]['object_id'] ) );
	}

	public function test_a_post_records_one_event() {
		update_option( 'my_plugin_mode', 'saved' );

		$rows = $this->flushed_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'my_plugin_mode', $rows[0]['object_id'] );
	}

	public function test_the_heartbeat_records_nothing_and_another_ajax_post_does() {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'heartbeat';
		update_option( 'my_plugin_mode', 'heartbeat' );
		$this->assertSame( array(), $this->flushed_rows() );

		$_REQUEST['action'] = 'my_plugin_save';
		update_option( 'my_plugin_mode', 'ajax' );
		$this->assertCount( 1, $this->flushed_rows() );
	}

	public function test_a_plugin_activation_on_a_get_records() {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		do_action( 'activate_plugin', 'my-plugin/my-plugin.php', false );
		add_option( 'my_plugin_settings', array( 'mode' => 'test' ) );
		do_action( 'activated_plugin', 'my-plugin/my-plugin.php', false );

		$this->assertSame( array( 'added' ), array_column( $this->flushed_rows(), 'action' ) );
	}

	public function test_a_plugin_activation_without_a_user_records() {
		wp_set_current_user( 0 );
		do_action( 'activate_plugin', 'my-plugin/my-plugin.php', false );
		add_option( 'my_plugin_settings', array( 'mode' => 'test' ) );
		do_action( 'activated_plugin', 'my-plugin/my-plugin.php', false );
		update_option( 'my_plugin_settings', array( 'mode' => 'live' ) );

		$rows = $this->flushed_rows();
		$this->assertSame( array( 'added' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'System', $rows[0]['user_label'] );
	}

	public function test_single_site_events_have_no_network_flag() {
		update_option( 'my_plugin_mode', 'a' );
		$rows = $this->flushed_rows();

		$this->assertArrayNotHasKey( 'network', $rows[0]['data'] );
	}

	/**
	 * Network options give the same actions with data.network true.
	 *
	 * @group ms-required
	 */
	public function test_a_network_option_change_is_flagged_as_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network options are multisite only.' );
		}
		add_site_option( 'my_network_mode', 'a' );
		update_site_option( 'my_network_mode', 'b' );
		delete_site_option( 'my_network_mode' );
		$rows = $this->flushed_rows();

		$this->assertSame( array( 'deleted', 'updated', 'added' ), array_column( $rows, 'action' ) );
		$this->assertSame( array( true, true, true ), array_column( array_column( $rows, 'data' ), 'network' ) );
		$this->assertSame( 'b', $rows[1]['data']['new'] );
	}

	/**
	 * Whether a Settings listener's callback is on updated_option.
	 *
	 * @return bool
	 */
	private function is_hooked(): bool {
		global $wp_filter;
		foreach ( $wp_filter['updated_option']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Settings ) {
					return true;
				}
			}
		}
		return false;
	}

	public function test_the_restoring_context_marks_one_event_only() {
		update_option( 'my_option', 'a' );
		$this->forget_buffer();
		Settings::restoring( 7 );
		update_option( 'my_option', 'b' );
		update_option( 'my_option', 'c' );
		$rows = $this->flushed_rows();
		$this->assertSame( 7, $rows[1]['data']['restored_from'] );
		$this->assertArrayNotHasKey( 'restored_from', $rows[0]['data'] );
		$this->assertSame( 'Changed setting my_option', Settings::restored() );
	}
}
