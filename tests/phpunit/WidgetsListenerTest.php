<?php
/**
 * Listeners\Widgets: widgets added, updated, removed and moved (F10; issue #264).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Listeners\Settings;
use Performant\ActivityLog\Listeners\Widgets;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Widgets.
 */
class WidgetsListenerTest extends RecorderTestCase {

	/**
	 * The newest event ID before the test's own steps.
	 *
	 * @var int
	 */
	private int $mark = 0;

	public function set_up() {
		parent::set_up();
		foreach ( array( 'added_option', 'updated_option', 'deleted_option', 'shutdown' ) as $hook ) {
			remove_all_actions( $hook );
		}
		( new Settings() )->hook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->instances( 'text', array( 3 => array( 'title' => 'Hello' ) ) );
		$this->place( array( 'text-3', 'search-2' ), array(), array() );
		$this->forget_buffer();
		$this->rows( 'setting' );
		$this->mark = (int) ( Store::query( array() )['rows'][0]['id'] ?? 0 );
		$this->forget_buffer();
		remove_all_actions( 'added_option' );
		remove_all_actions( 'updated_option' );
		remove_all_actions( 'shutdown' );
		( new Widgets() )->hook();
		( new Settings() )->hook();
	}

	/**
	 * Run shutdown, write the buffer and read the events of a type, oldest first.
	 *
	 * @param string $type The type.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( string $type = 'widget' ): array {
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		\Performant\ActivityLog\Recorder::flush();
		$rows = array_filter( Store::query( array( 'type' => $type ) )['rows'], fn( $row ) => (int) $row['id'] > $this->mark );
		return array_values( array_reverse( $rows ) );
	}

	/**
	 * Save the sidebars the way the widgets screen does.
	 *
	 * @param array<int, string> $main     Widgets in the main sidebar.
	 * @param array<int, string> $footer   Widgets in the footer.
	 * @param array<int, string> $inactive Widgets taken out of use.
	 */
	private function place( array $main, array $footer, array $inactive ): void {
		$layout                        = array();
		$layout['sidebar-1']           = $main;
		$layout['footer']              = $footer;
		$layout['wp_inactive_widgets'] = $inactive;
		$layout['array_version']       = 3;
		update_option( 'sidebars_widgets', $layout );
	}

	/**
	 * Save a widget type's instances.
	 *
	 * @param string                           $base      The widget type.
	 * @param array<int, array<string, mixed>> $instances Settings by number.
	 */
	private function instances( string $base, array $instances ): void {
		$instances['_multiwidget'] = 1;
		update_option( 'widget_' . $base, $instances );
	}

	public function test_adding_a_widget_to_a_sidebar_is_one_added_event() {
		$this->instances(
			'text',
			array(
				3 => array( 'title' => 'Hello' ),
				4 => array( 'title' => 'New' ),
			)
		);
		$this->place( array( 'text-3', 'search-2', 'text-4' ), array(), array() );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'added', $rows[0]['action'] );
		$this->assertSame( 'text-4', $rows[0]['object_id'] );
		$this->assertSame( 'sidebar-1', $rows[0]['data']['sidebar'] );
	}

	public function test_changing_the_title_is_an_updated_event_with_old_and_new() {
		$this->instances( 'text', array( 3 => array( 'title' => 'Changed' ) ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'updated', $rows[0]['action'] );
		$this->assertSame( 'Hello', $rows[0]['data']['old']['title'] );
		$this->assertSame( 'Changed', $rows[0]['data']['new']['title'] );
	}

	public function test_moving_to_another_sidebar_is_one_moved_event() {
		$this->place( array( 'search-2' ), array( 'text-3' ), array() );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'moved', $rows[0]['action'] );
		$this->assertSame( 'sidebar-1', $rows[0]['data']['from'] );
		$this->assertSame( 'footer', $rows[0]['data']['sidebar'] );
	}

	public function test_moving_to_inactive_is_removed() {
		$this->place( array( 'search-2' ), array(), array( 'text-3' ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'removed', $rows[0]['action'] );
		$this->assertSame( 'text-3', $rows[0]['object_id'] );
	}

	public function test_reordering_in_one_sidebar_and_a_no_change_save_record_nothing() {
		$this->place( array( 'search-2', 'text-3' ), array(), array() );
		$this->instances( 'text', array( 3 => array( 'title' => 'Hello' ) ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_a_block_widget_content_change_is_updated() {
		$this->instances( 'block', array( 2 => array( 'content' => 'one' ) ) );
		$this->place( array( 'text-3', 'search-2', 'block-2' ), array(), array() );
		$this->rows();
		$this->mark = (int) ( Store::query( array() )['rows'][0]['id'] ?? 0 );
		$this->instances( 'block', array( 2 => array( 'content' => 'two' ) ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'updated', $rows[0]['action'] );
		$this->assertSame( 'block-2', $rows[0]['object_id'] );
	}

	public function test_secrets_in_settings_are_masked() {
		$secrets = array(
			'title'   => 'Hello',
			'api_key' => 'abc',
			'other'   => str_repeat( 'a1', 20 ),
		);
		$this->instances( 'text', array( 3 => $secrets ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '[masked]', $rows[0]['data']['new']['api_key'] );
		$this->assertSame( '[masked]', $rows[0]['data']['new']['other'] );
	}

	public function test_the_options_are_not_also_setting_events() {
		$this->instances( 'text', array( 3 => array( 'title' => 'Changed' ) ) );
		$this->place( array( 'search-2' ), array( 'text-3' ), array() );
		$this->assertSame( array(), $this->rows( 'setting' ) );
	}
}
