<?php
/**
 * Listeners\WooSettings: WooCommerce's settings tabs, recorded once as `woocommerce` events with
 * masked values (F1; issue #27). Runs when the site has WooCommerce (bin/dev up with
 * WOOCOMMERCE=on); skips without it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.Security.NonceVerification -- WooCommerce's hooks, global and request, as WooCommerce has them.

use Performant\ActivityLog\Listeners\WooSettings;
use Performant\ActivityLog\Masker;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\WooSettings with Listeners\Settings, as Plugin::boot() hooks them.
 */
class WooSettingsListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: start the dev stack with WOOCOMMERCE=on to run these tests.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_userdata( $admin )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin );
		update_option( 'woocommerce_store_city', 'Leeds' );
		$this->forget_buffer();
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	public function test_saving_the_general_tab_with_a_new_city_is_one_event_with_both_cities() {
		$this->save_tab( 'general', array( 'woocommerce_store_city' => 'York' ) );
		$rows = $this->rows_for( 'woocommerce_store_city' );

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'woocommerce', 'settings_changed', 'option' ), array( $rows[0]['type'], $rows[0]['action'], $rows[0]['object_type'] ) );
		$this->assertSame( 'Changed WooCommerce setting woocommerce_store_city', $rows[0]['summary'] );
		$this->assertSame(
			array(
				'old' => 'Leeds',
				'new' => 'York',
				'tab' => 'general',
			),
			$rows[0]['data']
		);
	}

	public function test_a_tab_save_of_an_option_outside_the_recorded_list_records_nothing() {
		\Performant\ActivityLog\Settings::update( array( 'recorded_options' => 'blogname' ) );
		$this->forget_buffer();

		$this->save_tab( 'general', array( 'woocommerce_store_city' => 'York' ) );

		$this->assertSame( array(), $this->rows_for( 'woocommerce_store_city' ) );
	}

	public function test_one_change_is_one_event_not_one_from_each_listener() {
		$this->in_save(
			'general',
			static function () {
				update_option( 'woocommerce_store_city', 'Hull' );
			}
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'woocommerce', $rows[0]['type'] );
		$this->assertNull( WooSettings::tab() );
	}

	public function test_outside_a_save_a_change_is_an_ordinary_setting_event() {
		update_option( 'woocommerce_store_city', 'Hull' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'setting', 'updated' ), array( $rows[0]['type'], $rows[0]['action'] ) );
	}

	public function test_a_gateway_s_secret_key_is_masked_and_never_reaches_the_table() {
		global $wpdb;
		update_option( 'woocommerce_cheque_settings', array( 'enabled' => 'no' ) );
		$this->forget_buffer();

		$this->in_save(
			'checkout',
			static function () {
				update_option(
					'woocommerce_cheque_settings',
					array(
						'enabled'    => 'yes',
						'secret_key' => 'sk_live_abc',
					)
				);
			}
		);
		$rows = $this->rows_for( 'woocommerce_cheque_settings' );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'checkout', $rows[0]['data']['tab'] );
		$this->assertSame( Masker::MASK, $rows[0]['data']['new']['secret_key'] );
		$this->assertSame( 'yes', $rows[0]['data']['new']['enabled'] );
		$table = Store::table();
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE data LIKE %s", '%sk_live_abc%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Skips without WooCommerce; CI's `woocommerce` job is where it runs (#257).
	 */
	public function test_a_key_shaped_value_in_a_settings_tab_save_is_masked() {
		$this->in_save(
			'general',
			static function () {
				update_option( 'woocommerce_store_city', str_repeat( 'a1b2c3d4e5', 4 ) );
			}
		);
		$rows = $this->rows_for( 'woocommerce_store_city' );

		$this->assertCount( 1, $rows );
		$this->assertSame( Masker::MASK, $rows[0]['data']['new'] );
		$this->assertSame( 'Leeds', $rows[0]['data']['old'] );
	}

	public function test_woocommerce_churn_written_during_a_save_records_nothing() {
		$this->in_save(
			'general',
			static function () {
				update_option( 'woocommerce_admin_notices', array( 'x' ) );
				update_option( 'woocommerce_marketplace_suggestions', array( 'y' ) );
			}
		);

		$this->assertSame( array(), $this->flushed_rows() );
	}

	/**
	 * Save a tab as WooCommerce's settings screen does: the posted form, the nonce, WC_Admin_Settings::save().
	 *
	 * @param string               $tab    The tab's ID.
	 * @param array<string, mixed> $fields The posted fields.
	 */
	private function save_tab( string $tab, array $fields ): void {
		global $current_tab, $current_section;
		require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';
		// As WC_Admin_Menus::save_settings() sets them.
		$current_tab     = $tab; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$current_section = ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_POST           = $fields + array( 'save' => 'Save changes' );
		$_REQUEST        = $_POST + array( '_wpnonce' => wp_create_nonce( 'woocommerce-settings' ) );
		\WC_Admin_Settings::get_settings_pages();
		\WC_Admin_Settings::save();
	}

	/**
	 * Run a change inside a tab's save, with the hooks WC_Admin_Settings::save() fires around it.
	 *
	 * @param string   $tab    The tab's ID.
	 * @param callable $change Writes the options.
	 */
	private function in_save( string $tab, callable $change ): void {
		global $current_tab;
		$current_tab = $tab; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as WC_Admin_Menus::save_settings() sets it.
		do_action( 'check_admin_referer', 'woocommerce-settings', 1 );
		add_action( 'woocommerce_settings_save_' . $tab, $change );
		do_action( 'woocommerce_settings_save_' . $tab );
		do_action( 'woocommerce_update_options_' . $tab );
		do_action( 'woocommerce_update_options' );
	}

	/**
	 * The flushed rows for one option (a whole tab's save may be more rows than a page of the log).
	 *
	 * @param string $option The option name.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_for( string $option ): array {
		\Performant\ActivityLog\Recorder::flush();
		return Store::query( array( 'object_id' => $option ) )['rows'];
	}
}
