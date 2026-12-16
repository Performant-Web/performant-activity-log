<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Performant\ActivityLog\Listeners\WooOrders;
use Performant\ActivityLog\Listeners\WooProducts;
use Performant\ActivityLog\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFLOG_VERSION' ) );
		$this->assertTrue( defined( 'PERFLOG_FILE' ) );
		$this->assertTrue( defined( 'PERFLOG_DIR' ) );
		$this->assertFileExists( PERFLOG_FILE );
	}

	public function test_version_constant_matches_the_header() {
		$data = get_plugin_data( PERFLOG_FILE, false, false );
		$this->assertSame( $data['Version'], PERFLOG_VERSION );
	}

	/**
	 * Multisite (#153): network activation only, so the main site's prune always runs.
	 */
	public function test_the_header_makes_the_plugin_network_only() {
		$data = get_plugin_data( PERFLOG_FILE, false, false );
		$this->assertTrue( $data['Network'] );
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perflog_loaded' ) );
	}

	public function test_the_product_listener_is_hooked_only_when_woocommerce_is_active() {
		$hooked = false;
		foreach ( array( 'woocommerce_before_product_object_save', 'transition_post_status' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$hooked = $hooked || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WooProducts );
				}
			}
		}
		$this->assertSame( class_exists( 'WooCommerce' ), $hooked );
	}

	public function test_the_order_listener_is_hooked_only_when_woocommerce_is_active() {
		$hooked = false;
		foreach ( array( 'woocommerce_order_status_changed', 'wp_trash_post', 'shutdown' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$hooked = $hooked || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WooOrders );
				}
			}
		}
		$this->assertSame( class_exists( 'WooCommerce' ), $hooked );
	}

	public function test_boot_hooks_the_woocommerce_compatibility_declaration() {
		Plugin::boot();
		$this->assertSame( 10, has_action( 'before_woocommerce_init', array( Plugin::class, 'declare_woocommerce_compatibility' ) ) );
	}

	public function test_the_declaration_does_nothing_without_woocommerce() {
		if ( class_exists( FeaturesUtil::class ) ) {
			$this->markTestSkipped( 'WooCommerce is loaded: the HPOS spec covers the declaration.' );
		}
		$errors = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test listens for any notice or warning.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$errors ): bool {
				$errors[] = $message;
				return true;
			}
		);
		try {
			Plugin::declare_woocommerce_compatibility();
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $errors );
		$this->assertSame( 0, did_action( 'doing_it_wrong_run' ) );
	}

	public function test_woocommerce_lists_the_plugin_as_compatible_with_hpos() {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			$this->markTestSkipped( 'WooCommerce is not active on this site.' );
		}
		$plugins = FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' );
		$this->assertContains( plugin_basename( PERFLOG_FILE ), $plugins['compatible'] );
	}

	public function test_woocommerce_lists_the_plugin_as_compatible_with_block_checkout() {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			$this->markTestSkipped( 'WooCommerce is not active on this site.' );
		}
		$plugins = FeaturesUtil::get_compatible_plugins_for_feature( 'cart_checkout_blocks' );
		$this->assertContains( plugin_basename( PERFLOG_FILE ), $plugins['compatible'] );
	}

	public function test_the_header_declares_the_woocommerce_versions() {
		// WooCommerce adds these two headers the same way; the test adds them itself so it runs without WooCommerce too.
		$headers = static function ( array $headers ): array {
			return array_merge( $headers, array( 'WC requires at least', 'WC tested up to' ) );
		};
		add_filter( 'extra_plugin_headers', $headers );
		$data = get_plugin_data( PERFLOG_FILE, false, false );
		remove_filter( 'extra_plugin_headers', $headers );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $data['WC requires at least'] ?? '' );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $data['WC tested up to'] ?? '' );
		$this->assertTrue( version_compare( $data['WC requires at least'], $data['WC tested up to'], '<' ) );
	}
}
