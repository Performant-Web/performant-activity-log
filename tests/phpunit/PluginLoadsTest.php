<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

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

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perflog_loaded' ) );
	}
}
