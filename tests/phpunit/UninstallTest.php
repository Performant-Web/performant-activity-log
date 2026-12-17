<?php
/**
 * Uninstall (#38, SPEC §10): uninstall.php removes everything in Lifecycle's registry unless the
 * log is kept.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Lifecycle;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;
use Performant\ActivityLog\WeeklySummary;

/**
 * Covers uninstall.php and Lifecycle.
 */
class UninstallTest extends StoreTestCase {

	/**
	 * The second site on multisite, deleted in tear_down().
	 *
	 * @var int
	 */
	private int $second_site = 0;

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, as uninstall_plugin() defines it.
			define( 'WP_UNINSTALL_PLUGIN', 'performant-activity-log/performant-activity-log.php' );
		}
		if ( is_multisite() ) {
			$this->second_site = (int) self::factory()->blog->create();
		}
	}

	public function tear_down() {
		parent::tear_down();
		// Uninstall's DROP TABLE commits the test's writes: put the database back as it was, for real.
		wp_cache_flush();
		if ( $this->second_site ) {
			wpmu_delete_blog( $this->second_site, true );
		}
		$this->each_site(
			static function () {
				foreach ( Lifecycle::OPTIONS as $option ) {
					delete_option( $option );
				}
				foreach ( Lifecycle::CRON_HOOKS as $hook ) {
					wp_clear_scheduled_hook( $hook );
				}
			}
		);
		foreach ( Lifecycle::OPTIONS as $option ) {
			delete_site_option( $option );
		}
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_switch_off_removes_the_table_every_option_and_the_cron_event(): void {
		$this->write_everything( 0 );
		$this->uninstall();
		$this->assertNothingLeft();
	}

	public function test_no_saved_settings_removes_everything(): void {
		$this->write_everything( null );
		$this->uninstall();
		$this->assertNothingLeft();
	}

	public function test_switch_on_keeps_the_table_the_version_and_the_settings_only(): void {
		$this->write_everything( 1 );
		$this->uninstall();

		$this->assertTrue( Store::exists(), 'the table is kept' );
		$this->assertSame( 1, Settings::get( 'keep_log' ), 'the settings are kept' );
		$this->assertSame( Store::DB_VERSION, get_site_option( Store::VERSION_OPTION ), 'the schema version is kept' );
		$removed = array_diff( Lifecycle::OPTIONS, Lifecycle::KEPT_OPTIONS );
		$this->each_site(
			function () use ( $removed ) {
				foreach ( $removed as $option ) {
					$this->assertFalse( get_option( $option ), "{$option} is removed" );
				}
				foreach ( Lifecycle::CRON_HOOKS as $hook ) {
					$this->assertFalse( wp_next_scheduled( $hook ), "{$hook} is removed" );
				}
			}
		);
		foreach ( $removed as $option ) {
			$this->assertFalse( get_site_option( $option ), "network option {$option} is removed" );
		}
	}

	public function test_the_weekly_summary_is_registered_for_uninstall(): void {
		$this->assertContains( WeeklySummary::LAST_OPTION, Lifecycle::OPTIONS );
		$this->assertNotContains( WeeklySummary::LAST_OPTION, Lifecycle::KEPT_OPTIONS, 'it goes whatever the keep switch says' );
		$this->assertContains( WeeklySummary::HOOK, Lifecycle::CRON_HOOKS );
	}

	public function test_a_missing_table_finishes_without_a_notice(): void {
		global $wpdb;
		$this->drop_table();
		$this->write_everything( 0 );
		$this->uninstall();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertNothingLeft();
	}

	/**
	 * Store something under every registered name, on every site and network-wide: what the plugin
	 * writes, and more (a site option on a single site's options table, every option on every site).
	 *
	 * @param int|null $keep The keep switch to save, or null for no saved settings.
	 */
	private function write_everything( ?int $keep ): void {
		$this->each_site(
			static function () {
				foreach ( array_diff( Lifecycle::OPTIONS, array( Settings::OPTION ) ) as $option ) {
					update_option( $option, 'x', false );
				}
				foreach ( Lifecycle::CRON_HOOKS as $hook ) {
					wp_schedule_event( time(), 'daily', $hook );
				}
			}
		);
		if ( is_multisite() ) {
			foreach ( array_diff( Lifecycle::OPTIONS, array( Settings::OPTION ) ) as $option ) {
				update_site_option( $option, 'x' );
			}
		}
		update_site_option( Store::VERSION_OPTION, Store::DB_VERSION );
		if ( null !== $keep ) {
			Settings::update( array( 'keep_log' => (string) $keep ) );
		}
	}

	/**
	 * Run uninstall.php as WordPress does, with the real table dropped for real.
	 */
	private function uninstall(): void {
		$this->without_temporary_tables(
			static function () {
				include dirname( __DIR__, 2 ) . '/uninstall.php';
			}
		);
		wp_cache_flush();
	}

	/**
	 * No table, no option on any site or network-wide, no cron event.
	 */
	private function assertNothingLeft(): void {
		$this->assertFalse( Store::exists(), 'the table is dropped' );
		$this->each_site(
			function () {
				foreach ( Lifecycle::OPTIONS as $option ) {
					$this->assertFalse( get_option( $option ), "{$option} is removed on site " . get_current_blog_id() );
				}
				foreach ( Lifecycle::CRON_HOOKS as $hook ) {
					$this->assertFalse( wp_next_scheduled( $hook ), "{$hook} is unscheduled on site " . get_current_blog_id() );
				}
			}
		);
		foreach ( Lifecycle::OPTIONS as $option ) {
			$this->assertFalse( get_site_option( $option ), "network option {$option} is removed" );
		}
	}

	/**
	 * Run a callback on every site (the one site, on a single site).
	 *
	 * @param callable $callback Callback.
	 */
	private function each_site( callable $callback ): void {
		if ( ! is_multisite() ) {
			$callback();
			return;
		}
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$callback();
			restore_current_blog();
		}
	}
}
