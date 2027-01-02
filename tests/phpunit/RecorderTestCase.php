<?php
/**
 * Base for the Recorder tests: a real events table, a known client, and a clean buffer after each test.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Shared set-up and helpers.
 */
abstract class RecorderTestCase extends StoreTestCase {

	/**
	 * $_SERVER as it was before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $server = array();

	/**
	 * The error_log ini value to restore, when a test captured it.
	 *
	 * @var string|false|null
	 */
	private $error_log = null;

	public function set_up() {
		parent::set_up();
		// Events other tests' fixtures buffered (users they created) are not this test's.
		$this->forget_buffer();
		$this->server = $_SERVER;
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_USER_AGENT'] );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	}

	public function tear_down() {
		$_SERVER = $this->server;
		if ( null !== $this->error_log ) {
			ini_set( 'error_log', (string) $this->error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
		// Forget anything a test left in the buffer, so no test writes at the suite's shutdown.
		$this->forget_buffer();
		parent::tear_down();
	}

	/**
	 * Empty the Recorder's buffer without writing it, and unhook its flush.
	 */
	protected function forget_buffer(): void {
		$state = array(
			'buffer'    => array(),
			'overflow'  => 0,
			'collapsed' => array(),
		);
		foreach ( $state as $name => $value ) {
			$property = perflog_accessible( new \ReflectionProperty( Recorder::class, $name ) );
			if ( PHP_VERSION_ID < 80100 ) {
				// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}
		remove_action( 'shutdown', array( Recorder::class, 'flush' ) );
	}

	/**
	 * Unhook the settings listener, for tests of other listeners whose fixtures write options
	 * (switching a theme, creating a user). WP_UnitTestCase restores the hooks after each test.
	 */
	protected function without_setting_events(): void {
		foreach ( array( 'added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option' ) as $hook ) {
			remove_all_actions( $hook );
		}
	}

	/**
	 * Write the buffer and read back every row, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function flushed_rows(): array {
		Recorder::flush();
		return Store::query()['rows'];
	}

	/**
	 * A valid event.
	 *
	 * @param string               $summary   Summary.
	 * @param array<string, mixed> $overrides Keys to set.
	 * @return array<string, mixed>
	 */
	protected function recordable( string $summary, array $overrides = array() ): array {
		return array_merge(
			array(
				'type'        => 'content',
				'action'      => 'updated',
				'object_type' => 'post',
				'object_id'   => 42,
				'summary'     => $summary,
				'data'        => array( 'status' => array( 'draft', 'publish' ) ),
			),
			$overrides
		);
	}

	/**
	 * A setting event.
	 *
	 * @param string $name Option name.
	 * @return array<string, mixed>
	 */
	protected function setting( string $name ): array {
		return array(
			'type'      => 'setting',
			'action'    => 'updated',
			'object_id' => $name,
			'summary'   => "Updated {$name}",
		);
	}

	/**
	 * Record one event, flush, and read it back.
	 *
	 * @param array<string, mixed> $event The event.
	 * @return array<string, mixed>
	 */
	protected function record_one( array $event ): array {
		perflog_record( $event );
		Recorder::flush();
		return Store::query()['rows'][0];
	}

	/**
	 * Send the PHP error log to a temporary file for this test.
	 *
	 * @return string The file.
	 */
	protected function capture_error_log(): string {
		$file            = (string) wp_tempnam( 'perflog-error-log' );
		$this->error_log = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		return $file;
	}
}
