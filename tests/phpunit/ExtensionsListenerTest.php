<?php
/**
 * Listeners\Extensions: plugins and themes installed, activated, updated and deleted, and WordPress
 * core updates (F1; issue #14).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks, fired as core does.

use Performant\ActivityLog\Listeners\Extensions;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Extensions. Fixture plugins and themes are written to the real plugin and theme
 * folders, as the upgrader would, and removed after each test.
 */
class ExtensionsListenerTest extends RecorderTestCase {

	/** The hooks the listener uses. Core's own callbacks on them (update checks, redirects) are removed. */
	private const HOOKS = array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_pre_install', 'upgrader_install_package_result', 'upgrader_process_complete', 'delete_plugin', 'deleted_plugin', 'delete_theme', 'deleted_theme', '_core_updated_successfully' );

	/**
	 * Whether Plugin::boot() hooked an Extensions listener, seen before set_up() replaced it.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * The administrator who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Folders this test wrote.
	 *
	 * @var string[]
	 */
	private array $written = array();

	/**
	 * The theme to switch back to.
	 *
	 * @var string
	 */
	private string $stylesheet = '';

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->stylesheet = get_stylesheet();
		$this->booted     = $this->is_hooked();
		// A fresh listener alone on its hooks; WP_UnitTestCase restores the hooks after each test.
		foreach ( self::HOOKS as $hook ) {
			remove_all_actions( $hook );
		}
		( new Extensions() )->hook();
		// The fixtures are this process's own files: no credentials form.
		add_filter( 'filesystem_method', fn() => 'direct' );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	public function tear_down() {
		remove_all_filters( 'wp_doing_cron' );
		remove_all_filters( 'filesystem_method' );
		if ( get_stylesheet() !== $this->stylesheet ) {
			switch_theme( $this->stylesheet );
		}
		foreach ( $this->written as $folder ) {
			$this->remove_folder( $folder );
		}
		wp_clean_plugins_cache();
		wp_clean_themes_cache();
		parent::tear_down();
	}

	public function test_the_listener_is_hooked_on_every_request() {
		$this->assertTrue( $this->booted );
	}

	public function test_activating_and_deactivating_a_plugin_gives_two_events_with_name_file_and_version() {
		$file = $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.2.0' );
		activate_plugin( $file );
		deactivate_plugins( $file );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'plugin', 'activated', 'Activated plugin Fixture A', 'plugin', $file, $this->admin ),
				array( 'plugin', 'deactivated', 'Deactivated plugin Fixture A', 'plugin', $file, $this->admin ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
		$this->assertSame( 'Fixture A', $rows[0]['data']['name'] );
		$this->assertSame( '1.2.0', $rows[0]['data']['version'] );
		$this->assertSame( '1.2.0', $rows[1]['data']['version'] );
		$this->assertSame( is_multisite(), array_key_exists( 'network_wide', $rows[0]['data'] ) );
	}

	public function test_an_install_and_a_bulk_update_of_two_plugins_give_one_installed_and_two_updated_events() {
		$installed        = $this->plugin( 'perflog-fixture-new', 'Fixture New', '3.0.0' );
		$upgrader         = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->result = array( 'destination_name' => 'perflog-fixture-new' );
		$upgrader->skin->set_result( $upgrader->result );
		$this->complete( $upgrader, self::install( 'plugin' ) );

		$first  = $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.0.0' );
		$second = $this->plugin( 'perflog-fixture-b', 'Fixture B', '2.0.0' );
		$this->upgrade_item( 'plugin', $first, fn() => $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.1.0' ) );
		$this->upgrade_item( 'plugin', $second, fn() => $this->plugin( 'perflog-fixture-b', 'Fixture B', '2.5.0' ) );
		$this->complete(
			new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( $first, $second ),
			)
		);
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'plugin', 'installed', 'Installed plugin Fixture New 3.0.0', 'plugin', $installed, $this->admin ),
				array( 'plugin', 'updated', 'Updated plugin Fixture A from 1.0.0 to 1.1.0', 'plugin', $first, $this->admin ),
				array( 'plugin', 'updated', 'Updated plugin Fixture B from 2.0.0 to 2.5.0', 'plugin', $second, $this->admin ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
		$this->assertSame(
			array(
				'name'        => 'Fixture A',
				'version'     => '1.1.0',
				'old_version' => '1.0.0',
			),
			$rows[1]['data']
		);
		$this->assertSame( '2.0.0', $rows[2]['data']['old_version'] );
		$this->assertSame( '2.5.0', $rows[2]['data']['version'] );
	}

	public function test_a_failed_or_skipped_item_in_a_bulk_update_records_nothing_for_it() {
		$failed  = $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.0.0' );
		$current = $this->plugin( 'perflog-fixture-b', 'Fixture B', '2.0.0' );
		apply_filters( 'upgrader_pre_install', true, array( 'plugin' => $failed ) );
		apply_filters( 'upgrader_install_package_result', new \WP_Error( 'copy_failed', 'No.' ), array( 'plugin' => $failed ) );
		// $current was already up to date: the upgrader runs nothing for it.
		$this->complete(
			new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( $failed, $current ),
			)
		);
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_failed_install_records_nothing() {
		$this->plugin( 'perflog-fixture-new', 'Fixture New', '3.0.0' );
		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->skin->set_result( new \WP_Error( 'incompatible_archive', 'No.' ) );
		$this->complete( $upgrader, self::install( 'plugin' ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_theme_install_and_update_are_recorded_like_plugins() {
		$this->theme( 'perflog-theme-new', 'Theme New', '1.0.0' );
		$upgrader         = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->result = array( 'destination_name' => 'perflog-theme-new' );
		$upgrader->skin->set_result( $upgrader->result );
		$this->complete( $upgrader, self::install( 'theme' ) );

		$this->theme( 'perflog-theme-old', 'Theme Old', '1.0.0' );
		$this->upgrade_item( 'theme', 'perflog-theme-old', fn() => $this->theme( 'perflog-theme-old', 'Theme Old', '1.4.0' ) );
		$this->complete(
			new \Theme_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action' => 'update',
				'type'   => 'theme',
				'theme'  => 'perflog-theme-old',
			)
		);
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'theme', 'installed', 'Installed theme Theme New 1.0.0', 'theme', 'perflog-theme-new', $this->admin ),
				array( 'theme', 'updated', 'Updated theme Theme Old from 1.0.0 to 1.4.0', 'theme', 'perflog-theme-old', $this->admin ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
	}

	public function test_deleting_a_plugin_and_a_theme_gives_deleted_events_and_a_failed_deletion_none() {
		$file = $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.0.0' );
		$this->theme( 'perflog-theme-old', 'Theme Old', '1.0.0' );
		delete_plugins( array( $file ) );
		delete_theme( 'perflog-theme-old' );
		// A deletion the filesystem refused.
		do_action( 'delete_plugin', 'perflog-fixture-b/perflog-fixture-b.php' );
		do_action( 'deleted_plugin', 'perflog-fixture-b/perflog-fixture-b.php', false );
		do_action( 'delete_theme', 'perflog-theme-b' );
		do_action( 'deleted_theme', 'perflog-theme-b', false );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'plugin', 'deleted', 'Deleted plugin Fixture A', 'plugin', $file, $this->admin ),
				array( 'theme', 'deleted', 'Deleted theme Theme Old', 'theme', 'perflog-theme-old', $this->admin ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
		$this->assertSame( '1.0.0', $rows[0]['data']['version'] );
		$this->assertSame( '1.0.0', $rows[1]['data']['version'] );
	}

	public function test_a_broken_plugin_is_named_by_its_file() {
		$file = 'perflog-fixture-broken/perflog-fixture-broken.php';
		do_action( 'activated_plugin', $file, false );
		$row = $this->flushed_rows()[0];

		$this->assertSame( "Activated plugin {$file}", $row['summary'] );
		$this->assertSame( $file, $row['data']['name'] );
	}

	public function test_switching_theme_gives_one_activated_event_with_both_names() {
		$this->theme( 'perflog-theme-a', 'Theme A', '1.0.0' );
		$this->theme( 'perflog-theme-b', 'Theme B', '2.0.0' );
		switch_theme( 'perflog-theme-a' );
		$this->forget_buffer();
		switch_theme( 'perflog-theme-b' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'theme', 'activated', 'Switched theme from Theme A to Theme B', 'theme', 'perflog-theme-b', $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( 'Theme B', $rows[0]['data']['name'] );
		$this->assertSame( '2.0.0', $rows[0]['data']['version'] );
		$this->assertSame( 'perflog-theme-a', $rows[0]['data']['old_stylesheet'] );
		$this->assertSame( 'Theme A', $rows[0]['data']['old_name'] );
	}

	public function test_a_core_update_gives_one_event_with_both_versions() {
		$old = get_bloginfo( 'version' );
		do_action( '_core_updated_successfully', '99.1' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'core', 'updated', "Updated WordPress from {$old} to 99.1", 'core', 'wordpress', $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame(
			array(
				'version'     => '99.1',
				'old_version' => $old,
			),
			$rows[0]['data']
		);
	}

	public function test_an_update_under_cron_is_labelled_cron() {
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		$file = $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.0.0' );
		$this->upgrade_item( 'plugin', $file, fn() => $this->plugin( 'perflog-fixture-a', 'Fixture A', '1.0.1' ) );
		$this->complete(
			new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => $file,
			)
		);
		$row = $this->flushed_rows()[0];

		$this->assertSame( 'updated', $row['action'] );
		$this->assertSame( 'Cron', $row['user_label'] );
		$this->assertSame( 0, (int) $row['user_id'] );
	}

	public function test_translation_updates_record_nothing() {
		$this->complete(
			new \Language_Pack_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'       => 'update',
				'type'         => 'translation',
				'translations' => array(),
			)
		);
		$this->assertSame( array(), $this->flushed_rows() );
	}

	/**
	 * One item of an update, as the upgrader runs it: the old files are read, replaced, and the result filtered.
	 *
	 * @param string   $type    plugin or theme.
	 * @param string   $item    Plugin file or stylesheet.
	 * @param callable $replace Writes the new version.
	 */
	private function upgrade_item( string $type, string $item, callable $replace ): void {
		apply_filters( 'upgrader_pre_install', true, array( $type => $item ) );
		$replace();
		apply_filters( 'upgrader_install_package_result', array( 'destination_name' => dirname( $item ) ), array( $type => $item ) );
	}

	/**
	 * The end of an upgrader run, as core fires it, after clearing its caches.
	 *
	 * @param \WP_Upgrader         $upgrader   The upgrader.
	 * @param array<string, mixed> $hook_extra What ran.
	 */
	private function complete( \WP_Upgrader $upgrader, array $hook_extra ): void {
		wp_clean_plugins_cache();
		wp_clean_themes_cache();
		do_action( 'upgrader_process_complete', $upgrader, $hook_extra );
	}

	/**
	 * What an install run passes to upgrader_process_complete.
	 *
	 * @param string $type plugin or theme.
	 * @return array<string, string>
	 */
	private static function install( string $type ): array {
		return array(
			'type'   => $type,
			'action' => 'install',
		);
	}

	/**
	 * Whether an Extensions listener is on upgrader_process_complete.
	 *
	 * @return bool
	 */
	private function is_hooked(): bool {
		global $wp_filter;
		foreach ( isset( $wp_filter['upgrader_process_complete'] ) ? $wp_filter['upgrader_process_complete']->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Extensions ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Write a fixture plugin.
	 *
	 * @param string $slug    Folder and file name.
	 * @param string $name    Plugin Name header.
	 * @param string $version Version header.
	 * @return string The plugin file, relative to the plugins folder.
	 */
	private function plugin( string $slug, string $name, string $version ): string {
		$folder = WP_PLUGIN_DIR . '/' . $slug;
		$this->write( $folder, "{$slug}.php", "<?php\n/**\n * Plugin Name: {$name}\n * Version: {$version}\n */\n" );
		wp_clean_plugins_cache();
		return "{$slug}/{$slug}.php";
	}

	/**
	 * Write a fixture theme.
	 *
	 * @param string $stylesheet Folder name.
	 * @param string $name       Theme Name header.
	 * @param string $version    Version header.
	 */
	private function theme( string $stylesheet, string $name, string $version ): void {
		$folder = get_theme_root() . '/' . $stylesheet;
		$this->write( $folder, 'style.css', "/*\nTheme Name: {$name}\nVersion: {$version}\n*/\n" );
		$this->write( $folder, 'index.php', "<?php\n" );
		search_theme_directories( true );
		wp_clean_themes_cache();
	}

	/**
	 * Write a file into a folder, creating the folder, and remember the folder.
	 *
	 * @param string $folder   Folder.
	 * @param string $file     File name.
	 * @param string $contents Contents.
	 */
	private function write( string $folder, string $file, string $contents ): void {
		wp_mkdir_p( $folder );
		file_put_contents( "{$folder}/{$file}", $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->written[] = $folder;
	}

	/**
	 * Remove a fixture folder, if it is still there.
	 *
	 * @param string $folder Folder.
	 */
	private function remove_folder( string $folder ): void {
		foreach ( (array) glob( "{$folder}/*" ) as $file ) {
			wp_delete_file( (string) $file );
		}
		if ( is_dir( $folder ) ) {
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * The parts of a row the tests compare.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'] );
	}
}
