<?php
/**
 * Recorder: when the buffer is full, a setting event gives way to any other event (SPEC §7; issue #115).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers which events the per-request cap keeps.
 */
class RecorderOverflowTest extends RecorderTestCase {

	public function test_a_plugin_activation_displaces_the_newest_setting_event_on_a_full_buffer() {
		$this->record_settings( Recorder::MAX_EVENTS );
		perflog_record( $this->activated() );
		Recorder::flush();

		$this->assertSame( Recorder::MAX_EVENTS - 1, $this->total( 'setting' ) );
		$this->assertSame( 0, Store::query( array( 'search' => 'Updated opt_' . Recorder::MAX_EVENTS ) )['total'] );
		$this->assertSame( 1, Store::query( array( 'search' => 'Updated opt_' . ( Recorder::MAX_EVENTS - 1 ) ) )['total'] );
		$this->assertSame( 1, $this->total( 'plugin' ) );
		$this->assertSame( array( 'not_recorded' => 1 ), $this->overflow_data() );
	}

	public function test_the_displacing_event_is_appended_after_the_kept_settings() {
		$this->record_settings( Recorder::MAX_EVENTS );
		perflog_record( $this->activated() );
		$buffer = perflog_accessible( new \ReflectionProperty( Recorder::class, 'buffer' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
			$buffer->setAccessible( true );
		}
		$events = $buffer->getValue();

		$this->assertCount( Recorder::MAX_EVENTS, $events );
		$this->assertSame( 'Updated opt_1', $events[0]['summary'] );
		$this->assertSame( 'Updated opt_' . ( Recorder::MAX_EVENTS - 1 ), $events[ Recorder::MAX_EVENTS - 2 ]['summary'] );
		$this->assertSame( 'plugin', end( $events )['type'] );
	}

	public function test_with_no_setting_event_buffered_a_new_event_overflows_as_before() {
		for ( $i = 1; $i <= Recorder::MAX_EVENTS + 1; $i++ ) {
			perflog_record( $this->activated( "plugin-{$i}/plugin.php" ) );
		}
		Recorder::flush();

		$this->assertSame( Recorder::MAX_EVENTS, $this->total( 'plugin' ) );
		$this->assertSame( 0, Store::query( array( 'search' => 'plugin-' . ( Recorder::MAX_EVENTS + 1 ) . '/' ) )['total'] );
		$this->assertSame( array( 'not_recorded' => 1 ), $this->overflow_data() );
	}

	public function test_a_setting_event_on_a_full_buffer_overflows_as_before() {
		$this->record_settings( Recorder::MAX_EVENTS + 1 );
		Recorder::flush();

		$this->assertSame( Recorder::MAX_EVENTS, $this->total( 'setting' ) );
		$this->assertSame( 0, Store::query( array( 'search' => 'Updated opt_' . ( Recorder::MAX_EVENTS + 1 ) ) )['total'] );
		$this->assertSame( array( 'not_recorded' => 1 ), $this->overflow_data() );
	}

	public function test_a_woocommerce_settings_change_does_not_give_way() {
		for ( $i = 1; $i <= Recorder::MAX_EVENTS; $i++ ) {
			perflog_record(
				array(
					'type'      => 'woocommerce',
					'action'    => 'settings_changed',
					'object_id' => "wc_opt_{$i}",
					'summary'   => "Changed wc_opt_{$i}",
				)
			);
		}
		perflog_record( $this->activated() );
		Recorder::flush();

		$this->assertSame( Recorder::MAX_EVENTS, $this->total( 'woocommerce' ) );
		$this->assertSame( 0, $this->total( 'plugin' ) );
		$this->assertSame( array( 'not_recorded' => 1 ), $this->overflow_data() );
	}

	public function test_the_shutdown_write_is_still_one_insert_after_settings_gave_way() {
		$this->record_settings( Recorder::MAX_EVENTS );
		perflog_record( $this->activated() );
		perflog_record( $this->activated( 'other/other.php' ) );

		$inserts = 0;
		$count   = static function ( $sql ) use ( &$inserts ) {
			$inserts += str_starts_with( (string) $sql, 'INSERT INTO `' . Store::table() . '`' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		Recorder::flush();
		remove_filter( 'query', $count );

		$this->assertSame( 1, $inserts );
		$this->assertSame( 2, $this->total( 'plugin' ) );
		$this->assertSame( array( 'not_recorded' => 2 ), $this->overflow_data() );
	}

	/**
	 * Record $count setting events, opt_1 to opt_$count.
	 *
	 * @param int $count How many.
	 */
	private function record_settings( int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			perflog_record( $this->setting( "opt_{$i}" ) );
		}
	}

	/**
	 * A plugin activated event.
	 *
	 * @param string $plugin The plugin file.
	 * @return array<string, mixed>
	 */
	private function activated( string $plugin = 'litespeed-cache/litespeed-cache.php' ): array {
		return array(
			'type'        => 'plugin',
			'action'      => 'activated',
			'object_type' => 'plugin',
			'object_id'   => $plugin,
			'summary'     => "Activated {$plugin}",
		);
	}

	/**
	 * Rows of one type in the table.
	 *
	 * @param string $type The event type.
	 */
	private function total( string $type ): int {
		return Store::query( array( 'type' => $type ) )['total'];
	}

	/**
	 * The one overflow row's data.
	 *
	 * @return array<string, mixed>
	 */
	private function overflow_data(): array {
		$rows = Store::query( array( 'type' => 'system' ) )['rows'];
		$this->assertSame( array( 'overflow' ), array_column( $rows, 'action' ) );
		return $rows[0]['data'];
	}
}
