<?php
/**
 * Listeners\Translations: translation updates, one event per item and language that succeeded (F11; issue #265).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks, fired as core does.

use Performant\ActivityLog\Listeners\Translations;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Translations. The language packs are not downloaded: the upgrader's hooks are fired with the
 * arguments core passes, once per pack and then for the whole run.
 */
class TranslationsListenerTest extends RecorderTestCase {

	/**
	 * Folders this test wrote.
	 *
	 * @var string[]
	 */
	private array $written = array();

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-language-pack-upgrader.php';
		// A fresh listener alone on its hooks; WP_UnitTestCase restores the hooks after each test.
		remove_all_actions( 'upgrader_process_complete' );
		remove_all_filters( 'upgrader_install_package_result' );
		( new Translations() )->hook();
		$this->forget_buffer();
	}

	public function tear_down() {
		foreach ( $this->written as $folder ) {
			$this->remove_folder( $folder );
		}
		wp_clean_plugins_cache();
		wp_clean_themes_cache();
		parent::tear_down();
	}

	public function test_a_plugin_translated_into_two_languages_gives_two_events() {
		$this->plugin( 'perflog-fixture-a', 'Fixture A', '1.2.0' );
		$de = $this->pack( 'plugin', 'perflog-fixture-a', 'de_DE', '1.2.0' );
		$fr = $this->pack( 'plugin', 'perflog-fixture-a', 'fr_FR', '1.2.0' );
		$this->succeed( $de );
		$this->succeed( $fr );
		$this->complete( array( $de, $fr ) );

		$this->assertSame(
			array(
				array( 'updated', 'plugin', 'perflog-fixture-a', 'Updated the de_DE translation of Fixture A' ),
				array( 'updated', 'plugin', 'perflog-fixture-a', 'Updated the fr_FR translation of Fixture A' ),
			),
			$this->shapes()
		);
		$rows = array_reverse( $this->flushed_rows() );
		$this->assertSame(
			array(
				'language' => 'de_DE',
				'type'     => 'plugin',
				'version'  => '1.2.0',
			),
			$rows[0]['data']
		);
		$this->assertSame( 'fr_FR', $rows[1]['data']['language'] );
	}

	public function test_a_run_where_every_pack_failed_records_nothing() {
		$de = $this->pack( 'plugin', 'perflog-fixture-a', 'de_DE', '1.2.0' );
		$fr = $this->pack( 'plugin', 'perflog-fixture-a', 'fr_FR', '1.2.0' );
		$this->fail_pack( $de );
		$this->fail_pack( $fr );
		$this->complete( array( $de, $fr ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_with_one_pack_of_two_failed_one_event_is_recorded() {
		$de = $this->pack( 'plugin', 'perflog-fixture-a', 'de_DE', '1.2.0' );
		$fr = $this->pack( 'plugin', 'perflog-fixture-a', 'fr_FR', '1.2.0' );
		$this->fail_pack( $de );
		$this->succeed( $fr );
		$this->complete( array( $de, $fr ) );

		$this->assertSame(
			array( array( 'updated', 'plugin', 'perflog-fixture-a', 'Updated the fr_FR translation of perflog-fixture-a' ) ),
			$this->shapes()
		);
	}

	public function test_a_core_pack_gives_an_event_on_core_wordpress() {
		$core = $this->pack( 'core', 'default', 'de_DE', '6.9' );
		$this->succeed( $core );
		$this->complete( array( $core ) );

		$this->assertSame(
			array( array( 'updated', 'core', 'wordpress', 'Updated the de_DE translation of WordPress' ) ),
			$this->shapes()
		);
	}

	public function test_a_theme_pack_gives_an_event_on_the_theme_slug() {
		$theme = $this->pack( 'theme', 'perflog-theme-a', 'fr_FR', '2.0.0' );
		$this->succeed( $theme );
		$this->complete( array( $theme ) );

		$this->assertSame(
			array( array( 'updated', 'theme', 'perflog-theme-a', 'Updated the fr_FR translation of perflog-theme-a' ) ),
			$this->shapes()
		);
		$this->assertSame( 'theme', array_reverse( $this->flushed_rows() )[0]['data']['type'] );
	}

	public function test_a_plugin_update_run_gives_no_translation_event() {
		$this->succeed( $this->pack( 'plugin', 'perflog-fixture-a', 'de_DE', '1.2.0' ) );
		do_action(
			'upgrader_process_complete',
			new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array(),
			)
		);

		$this->assertSame( array(), $this->flushed_rows() );
	}

	/**
	 * A language pack as the upgrader lists it.
	 *
	 * @param string $type    core, plugin or theme.
	 * @param string $slug    The plugin's or theme's slug; `default` for core.
	 * @param string $locale  The locale.
	 * @param string $version The pack's version.
	 * @return array<string, string>
	 */
	private function pack( string $type, string $slug, string $locale, string $version ): array {
		return array(
			'type'     => $type,
			'slug'     => $slug,
			'language' => $locale,
			'version'  => $version,
		);
	}

	/**
	 * One pack's result, as the upgrader filters it: an array when the pack installed.
	 *
	 * @param array<string, string> $pack   The pack.
	 * @param mixed                 $result The result.
	 */
	private function result( array $pack, $result ): void {
		apply_filters(
			'upgrader_install_package_result',
			$result,
			array(
				'language_update'      => (object) $pack,
				'language_update_type' => $pack['type'],
			)
		);
	}

	private function succeed( array $pack ): void {
		$this->result( $pack, array( 'destination_name' => $pack['slug'] ) );
	}

	private function fail_pack( array $pack ): void {
		$this->result( $pack, new \WP_Error( 'download_failed', 'No.' ) );
	}

	/**
	 * The end of a translation run, as Language_Pack_Upgrader fires it: every pack is listed, failed ones too.
	 *
	 * @param array<int, array<string, string>> $packs What the run tried.
	 */
	private function complete( array $packs ): void {
		wp_clean_plugins_cache();
		do_action(
			'upgrader_process_complete',
			new \Language_Pack_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'       => 'update',
				'type'         => 'translation',
				'bulk'         => true,
				'translations' => $packs,
			)
		);
	}

	/**
	 * The events, oldest first, as action, object type, object ID and summary.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function shapes(): array {
		return array_map(
			fn( array $row ) => array( $row['action'], $row['object_type'], $row['object_id'], $row['summary'] ),
			array_reverse( $this->flushed_rows() )
		);
	}

	/**
	 * Write a fixture plugin.
	 *
	 * @param string $slug    Folder and file name.
	 * @param string $name    Plugin Name header.
	 * @param string $version Version header.
	 */
	private function plugin( string $slug, string $name, string $version ): void {
		$folder = WP_PLUGIN_DIR . '/' . $slug;
		$this->write( $folder, "{$slug}.php", "<?php\n/**\n * Plugin Name: {$name}\n * Version: {$version}\n */\n" );
		wp_clean_plugins_cache();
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
}
