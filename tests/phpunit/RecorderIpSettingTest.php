<?php
/**
 * The "IP addresses" setting in the recorder, and the privacy-policy text (SPEC F4, §10; issue #33).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Plugin;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers the setting's effect on recorded events, the failed-login collapse and the policy text.
 */
class RecorderIpSettingTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
	}

	public function test_the_default_stores_the_full_address() {
		$this->assertSame( Settings::IP_FULL, Settings::get( 'ip_addresses' ) );
		$this->assertSame( '203.0.113.7', $this->record_one( $this->recordable( 'Saved' ) )['ip'] );
	}

	/**
	 * The stored address for each setting value.
	 *
	 * @return array<string, array{int, string, string}>
	 */
	public function settings(): array {
		return array(
			'full, IPv4'       => array( Settings::IP_FULL, '203.0.113.7', '203.0.113.7' ),
			'anonymised, IPv4' => array( Settings::IP_ANONYMISED, '203.0.113.7', '203.0.113.0' ),
			'anonymised, IPv6' => array( Settings::IP_ANONYMISED, '2001:db8:1:2:3:4:5:6', '2001:db8:1:2::' ),
			"don't store"      => array( Settings::IP_NONE, '203.0.113.7', '' ),
		);
	}

	/**
	 * Each setting stores the address as it says.
	 *
	 * @dataProvider settings
	 *
	 * @param int    $setting  The setting.
	 * @param string $client   REMOTE_ADDR.
	 * @param string $expected The stored address.
	 */
	public function test_a_recorded_event_stores_the_address_as_set( int $setting, string $client, string $expected ) {
		$this->assertSame( array(), Settings::update( array( 'ip_addresses' => (string) $setting ) ) );
		$_SERVER['REMOTE_ADDR'] = $client;

		$this->assertSame( $expected, $this->record_one( $this->recordable( 'Saved' ) )['ip'] );
	}

	public function test_the_setting_applies_after_the_perflog_ip_filter() {
		Settings::update( array( 'ip_addresses' => (string) Settings::IP_ANONYMISED ) );
		add_filter( 'perflog_ip', static fn () => '198.51.100.77' );

		$this->assertSame( '198.51.100.0', $this->record_one( $this->recordable( 'Saved' ) )['ip'] );
	}

	public function test_an_unknown_value_is_rejected_and_keeps_the_saved_one() {
		Settings::update( array( 'ip_addresses' => (string) Settings::IP_ANONYMISED ) );

		$this->assertArrayHasKey( 'ip_addresses', Settings::update( array( 'ip_addresses' => '3' ) ) );
		$this->assertSame( Settings::IP_ANONYMISED, Settings::get( 'ip_addresses' ) );
	}

	public function test_failed_logins_from_one_network_collapse_into_one_row_when_anonymised() {
		Settings::update( array( 'ip_addresses' => (string) Settings::IP_ANONYMISED ) );
		self::factory()->user->create( array( 'user_login' => 'alice' ) );
		$this->forget_buffer();

		foreach ( array( '203.0.113.5', '203.0.113.9', '203.0.113.5', '203.0.113.9', '203.0.113.5' ) as $client ) {
			$_SERVER['REMOTE_ADDR'] = $client;
			wp_authenticate( 'alice', 'wrong' );
			Recorder::flush();
		}
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 5, $rows[0]['data']['count'] );
		$this->assertSame( '203.0.113.0', $rows[0]['ip'] );
	}

	public function test_a_single_site_reads_the_setting_with_no_query() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite the settings are a network option, read once at shutdown (SPEC §8).' );
		}
		global $wpdb;
		foreach ( array( false, true ) as $saved ) {
			if ( $saved ) {
				Settings::update( array( 'ip_addresses' => (string) Settings::IP_ANONYMISED ) );
			}
			perflog_record( $this->recordable( 'Saved' ) );
			$queries = $wpdb->num_queries;
			Recorder::flush();
			$this->assertSame( 1, $wpdb->num_queries - $queries, $saved ? 'saved settings' : 'settings never saved' );
		}
	}

	public function test_the_privacy_policy_text_is_registered_and_names_what_is_kept_and_for_how_long() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$this->assertSame( 10, has_action( 'admin_init', array( Plugin::class, 'add_privacy_policy_content' ) ) );

		// wp_add_privacy_policy_content() wants the admin and admin_init: fire only our callback there.
		set_current_screen( 'dashboard' );
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( Plugin::class, 'add_privacy_policy_content' ) );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.

		set_current_screen( 'front' );
		$property = perflog_accessible( new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
			$property->setAccessible( true );
		}
		$registered = array_column( (array) $property->getValue(), 'policy_text', 'plugin_name' );
		$this->assertArrayHasKey( 'Performant Activity Log', $registered );
		$text = $registered['Performant Activity Log'];
		foreach ( array( 'IP address', 'browser', 'display name', 'Tools → Activity Log → Settings', '60 days', 'daily clean-up', 'By default, only administrators' ) as $needle ) {
			$this->assertStringContainsString( $needle, $text );
		}
	}
}
