<?php
/**
 * Listeners\Menus: menus, their items and locations (F10; issue #263).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Listeners\Menus;
use Performant\ActivityLog\Listeners\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Menus.
 */
class MenusListenerTest extends RecorderTestCase {

	private const HOOKS = array( 'created_term', 'edit_terms', 'edited_term', 'delete_term', 'before_delete_post', 'added_option', 'updated_option', 'deleted_option', 'shutdown' );

	/**
	 * The newest event ID before the test's own steps.
	 *
	 * @var int
	 */
	private int $mark = 0;

	/**
	 * Settle the setup's events: later reads see only newer ones.
	 */
	private function settle(): void {
		$this->rows();
		$this->mark = (int) ( Store::query( array() )['rows'][0]['id'] ?? 0 );
		$this->forget_buffer();
	}

	public function set_up() {
		parent::set_up();
		// A fresh listener alone on its hooks; WP_UnitTestCase restores the hooks after each test.
		foreach ( self::HOOKS as $hook ) {
			remove_all_actions( $hook );
		}
		remove_all_filters( 'wp_insert_post_data' );
		remove_all_filters( 'add_post_metadata' );
		remove_all_filters( 'update_post_metadata' );
		( new Menus() )->hook();
		( new Settings() )->hook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->forget_buffer();
	}

	public function tear_down() {
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * Run shutdown, write the buffer and read the events of a type, oldest first.
	 *
	 * @param string $type The type.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( string $type = 'menu' ): array {
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		\Performant\ActivityLog\Recorder::flush();
		$rows = array_filter( Store::query( array( 'type' => $type ) )['rows'], fn( $row ) => (int) $row['id'] > $this->mark );
		return array_values( array_reverse( $rows ) );
	}

	/**
	 * A menu with some items, then a fresh request.
	 *
	 * @param int $count Items.
	 * @return array{0: int, 1: array<int, int>} The menu and its item IDs.
	 */
	private function menu_with_items( int $count ): array {
		$menu = wp_create_nav_menu( 'Main' );
		$ids  = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = $this->add_item( $menu, 'Item ' . $i, $i );
		}
		$this->settle();
		$this->reset_listener();
		return array( $menu, $ids );
	}

	/**
	 * Start a request: only one listener on the item hooks, holding nothing.
	 */
	private function reset_listener(): void {
		remove_all_filters( 'wp_insert_post_data' );
		remove_all_filters( 'add_post_metadata' );
		remove_all_filters( 'update_post_metadata' );
		remove_all_actions( 'before_delete_post' );
		remove_all_actions( 'created_term' );
		remove_all_actions( 'edit_terms' );
		remove_all_actions( 'edited_term' );
		remove_all_actions( 'delete_term' );
		remove_all_actions( 'added_option' );
		remove_all_actions( 'updated_option' );
		remove_all_actions( 'shutdown' );
		( new Menus() )->hook();
		( new Settings() )->hook();
	}

	private function add_item( int $menu, string $title, int $position = 0, int $item_id = 0, int $parent_id = 0 ): int {
		return wp_update_nav_menu_item(
			$menu,
			$item_id,
			array(
				'menu-item-title'     => $title,
				'menu-item-url'       => 'https://example.org/' . sanitize_title( $title ),
				'menu-item-status'    => 'publish',
				'menu-item-position'  => $position,
				'menu-item-parent-id' => $parent_id,
			)
		);
	}

	public function test_creating_a_menu_is_one_created_event() {
		$id = wp_create_nav_menu( 'Main' );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['action'] );
		$this->assertSame( 'menu', $rows[0]['object_type'] );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
		$this->assertSame( 'Created menu “Main”', $rows[0]['summary'] );
		$this->assertSame( array(), $this->rows( 'taxonomy' ) );
	}

	public function test_renaming_a_menu_gives_renamed_with_old_and_new() {
		$id = wp_create_nav_menu( 'Main' );
		$this->settle();
		$this->reset_listener();

		wp_update_nav_menu_object( $id, array( 'menu-name' => 'Primary' ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'renamed', $rows[0]['action'] );
		$this->assertSame( 'Main', $rows[0]['data']['old'] );
		$this->assertSame( 'Primary', $rows[0]['data']['new'] );
	}

	public function test_saving_a_menu_without_a_new_name_records_nothing() {
		$id = wp_create_nav_menu( 'Main' );
		$this->settle();
		$this->reset_listener();

		wp_update_nav_menu_object( $id, array( 'menu-name' => 'Main' ) );

		$this->assertSame( array(), $this->rows() );
	}

	public function test_an_added_and_a_renamed_item_is_one_items_changed_event() {
		list( $menu, $ids ) = $this->menu_with_items( 3 );

		$this->add_item( $menu, 'Four', 4 );
		$this->add_item( $menu, 'Two renamed', 2, $ids[1] );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'items_changed', $rows[0]['action'] );
		$this->assertSame( 1, $rows[0]['data']['added'] );
		$this->assertSame( 0, $rows[0]['data']['removed'] );
		$this->assertSame( 1, $rows[0]['data']['changed'] );
		$this->assertSame( array( 'Four', 'Two renamed' ), $rows[0]['data']['items'] );
		$this->assertSame( 'Changed menu “Main”: 1 added, 0 removed, 1 changed', $rows[0]['summary'] );
		$this->assertSame( array(), $this->rows( 'content' ) );
	}

	public function test_a_save_that_changes_nothing_records_nothing() {
		list( $menu, $ids ) = $this->menu_with_items( 3 );

		$this->add_item( $menu, 'Item 2', 2, $ids[1] );

		$this->assertSame( array(), $this->rows() );
	}

	public function test_reordering_only_records_nothing() {
		list( $menu, $ids ) = $this->menu_with_items( 3 );

		$this->add_item( $menu, 'Item 1', 3, $ids[0] );
		$this->add_item( $menu, 'Item 3', 1, $ids[2] );

		$this->assertSame( array(), $this->rows() );
	}

	public function test_removing_an_item_counts_it_removed() {
		list( , $ids ) = $this->menu_with_items( 3 );

		wp_delete_post( $ids[2], true );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 1, $rows[0]['data']['removed'] );
		$this->assertSame( array( 'Item 3' ), $rows[0]['data']['items'] );
	}

	public function test_a_new_parent_is_a_change() {
		list( $menu, $ids ) = $this->menu_with_items( 3 );

		$this->add_item( $menu, 'Item 3', 3, $ids[2], $ids[0] );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 1, $rows[0]['data']['changed'] );
	}

	public function test_thirty_items_list_twenty_titles_and_count_thirty() {
		list( $menu ) = $this->menu_with_items( 0 );

		for ( $i = 1; $i <= 30; $i++ ) {
			$this->add_item( $menu, 'New ' . $i, $i );
		}

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 30, $rows[0]['data']['added'] );
		$this->assertCount( 20, $rows[0]['data']['items'] );
	}

	public function test_assigning_a_location_gives_one_locations_event_and_no_setting_event() {
		$menu = wp_create_nav_menu( 'Main' );
		$this->settle();
		$this->reset_listener();

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'locations_changed', $rows[0]['action'] );
		$this->assertSame( (string) $menu, (string) $rows[0]['object_id'] );
		$this->assertSame( array(), $rows[0]['data']['old'] );
		$this->assertSame( array( 'primary' => $menu ), $rows[0]['data']['new'] );
		$this->assertSame( 'Changed menu locations for “Main”', $rows[0]['summary'] );
		$this->assertSame( array(), $this->rows( 'setting' ) );
	}

	public function test_moving_a_location_between_menus_records_one_event_per_menu() {
		$one = wp_create_nav_menu( 'One' );
		$two = wp_create_nav_menu( 'Two' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $one ) );
		$this->settle();
		$this->reset_listener();

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $two ) );

		$this->assertCount( 2, $this->rows() );
	}

	public function test_another_theme_mod_still_gives_its_setting_event() {
		set_theme_mod( 'background_color', 'ffffff' );
		$this->settle();
		$this->reset_listener();

		set_theme_mod( 'background_color', '000000' );

		$this->assertCount( 1, $this->rows( 'setting' ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_deleting_a_menu_records_deleted_with_its_name_and_nothing_else() {
		list( $menu ) = $this->menu_with_items( 2 );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		$this->settle();
		$this->reset_listener();

		wp_delete_nav_menu( $menu );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'deleted', $rows[0]['action'] );
		$this->assertSame( 'Deleted menu “Main”', $rows[0]['summary'] );
		$this->assertSame( array(), $this->rows( 'taxonomy' ) );
		$this->assertSame( array(), $this->rows( 'content' ) );
	}
}
