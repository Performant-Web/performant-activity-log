<?php
/**
 * Plugins and themes installed, activated, updated and deleted, and WordPress core updates, as
 * `plugin`, `theme` and `core` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's plugin, theme and upgrader hooks into events (F1). An update is seen in three
 * steps per item: `upgrader_pre_install` (the old version is read from the files still in place),
 * `upgrader_install_package_result` (the item succeeded or failed), then `upgrader_process_complete`
 * once for the whole run, where each item that succeeded is recorded. Headers are read from the
 * files, never from the database: no query of ours until the recorder's INSERT at shutdown.
 */
final class Extensions {

	/** The object ID of core events. */
	private const CORE = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- an ID, not text.

	/** The extension types this class records. */
	private const TYPES = array( 'plugin', 'theme' );

	/**
	 * The WordPress version this request started with.
	 *
	 * @var string
	 */
	private string $wp_version = '';

	/**
	 * Versions read before an update, by "type:item".
	 *
	 * @var array<string, string>
	 */
	private array $old = array();

	/**
	 * Items whose update succeeded in this run, by "type:item".
	 *
	 * @var array<string, true>
	 */
	private array $done = array();

	/**
	 * Headers read before a deletion, by "type:item".
	 *
	 * @var array<string, array{name: string, version: string}>
	 */
	private array $deleting = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		// Before any upgrade can run: update_core() changes it.
		$this->wp_version = (string) ( $GLOBALS['wp_version'] ?? '' );

		add_action( 'activated_plugin', array( $this, 'activated' ), 10, 2 );
		add_action( 'deactivated_plugin', array( $this, 'deactivated' ) );
		add_action( 'switch_theme', array( $this, 'switched' ), 10, 3 );
		add_filter( 'upgrader_pre_install', array( $this, 'before_install' ), 10, 2 );
		add_filter( 'upgrader_install_package_result', array( $this, 'after_install' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'completed' ), 10, 2 );
		foreach ( self::TYPES as $type ) {
			add_action( "delete_{$type}", fn( $item ) => $this->before_delete( $type, $item ) );
			add_action( "deleted_{$type}", fn( $item, $deleted ) => $this->deleted( $type, $item, $deleted ), 10, 2 );
		}
		add_action( '_core_updated_successfully', array( $this, 'core_updated' ) );
	}

	/**
	 * A plugin was activated.
	 *
	 * @param mixed $file         The plugin file, relative to the plugins folder.
	 * @param mixed $network_wide Whether it was activated for the whole network.
	 */
	public function activated( $file, $network_wide = false ): void {
		$header = self::header( 'plugin', (string) $file );
		$data   = $header + ( is_multisite() ? array( 'network_wide' => (bool) $network_wide ) : array() );
		/* translators: %s: plugin name. */
		self::record( 'plugin', 'activated', (string) $file, $data, sprintf( __( 'Activated plugin %s', 'performant-activity-log' ), $header['name'] ) );
	}

	/**
	 * A plugin was deactivated.
	 *
	 * @param mixed $file The plugin file, relative to the plugins folder.
	 */
	public function deactivated( $file ): void {
		$header = self::header( 'plugin', (string) $file );
		/* translators: %s: plugin name. */
		self::record( 'plugin', 'deactivated', (string) $file, $header, sprintf( __( 'Deactivated plugin %s', 'performant-activity-log' ), $header['name'] ) );
	}

	/**
	 * The active theme changed.
	 *
	 * @param mixed $new_name  The new theme's name.
	 * @param mixed $new_theme The new theme.
	 * @param mixed $old_theme The theme before.
	 */
	public function switched( $new_name, $new_theme, $old_theme = null ): void {
		if ( ! $new_theme instanceof \WP_Theme ) {
			return;
		}
		$new  = self::header( 'theme', $new_theme->get_stylesheet() );
		$old  = $old_theme instanceof \WP_Theme ? self::header( 'theme', $old_theme->get_stylesheet() ) : array( 'name' => '' );
		$data = $new + array(
			'old_stylesheet' => $old_theme instanceof \WP_Theme ? $old_theme->get_stylesheet() : '',
			'old_name'       => $old['name'],
		);
		/* translators: 1: the theme before, 2: the new theme. */
		self::record( 'theme', 'activated', $new_theme->get_stylesheet(), $data, sprintf( __( 'Switched theme from %1$s to %2$s', 'performant-activity-log' ), $old['name'], $new['name'] ) );
	}

	/**
	 * An item is about to be replaced: read its version while the old files are in place.
	 *
	 * @param mixed $response   The filtered value, passed through.
	 * @param mixed $hook_extra What is being installed.
	 * @return mixed
	 */
	public function before_install( $response, $hook_extra = array() ) {
		foreach ( self::TYPES as $type ) {
			if ( is_array( $hook_extra ) && is_string( $hook_extra[ $type ] ?? null ) ) {
				$this->old[ "{$type}:{$hook_extra[ $type ]}" ] = self::header( $type, $hook_extra[ $type ] )['version'];
			}
		}
		return $response;
	}

	/**
	 * An item's install finished: note whether it succeeded.
	 *
	 * @param mixed $result     The result, passed through: a WP_Error when it failed.
	 * @param mixed $hook_extra What was installed.
	 * @return mixed
	 */
	public function after_install( $result, $hook_extra = array() ) {
		foreach ( self::TYPES as $type ) {
			if ( is_array( $hook_extra ) && is_string( $hook_extra[ $type ] ?? null ) && is_array( $result ) ) {
				$this->done[ "{$type}:{$hook_extra[ $type ]}" ] = true;
			}
		}
		return $result;
	}

	/**
	 * An upgrader run ended: record what it installed or updated. Translations are Listeners\Translations' (F11).
	 *
	 * @param mixed $upgrader   The upgrader.
	 * @param mixed $hook_extra What ran: type, action, and plugin(s) or theme(s).
	 */
	public function completed( $upgrader, $hook_extra = array() ): void {
		$type = is_array( $hook_extra ) ? ( $hook_extra['type'] ?? '' ) : '';
		if ( ! in_array( $type, self::TYPES, true ) || ! $upgrader instanceof \WP_Upgrader ) {
			return;
		}
		if ( 'install' === ( $hook_extra['action'] ?? '' ) ) {
			$this->installed( $type, $upgrader );
			return;
		}
		if ( 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}
		$items = $hook_extra[ "{$type}s" ] ?? ( isset( $hook_extra[ $type ] ) ? array( $hook_extra[ $type ] ) : array() );
		foreach ( (array) $items as $item ) {
			if ( is_string( $item ) ) {
				$this->updated( $type, $item );
			}
		}
	}

	/**
	 * A plugin or theme is about to be deleted: read its header while the files are there.
	 *
	 * @param string $type plugin or theme.
	 * @param mixed  $item The plugin file or the theme's folder.
	 */
	private function before_delete( string $type, $item ): void {
		$item                                = (string) $item;
		$this->deleting[ "{$type}:{$item}" ] = self::header( $type, $item );
	}

	/**
	 * WordPress was updated.
	 *
	 * @param mixed $version The new version.
	 */
	public function core_updated( $version ): void {
		$data = array(
			'version'     => (string) $version,
			'old_version' => $this->wp_version,
		);
		/* translators: 1: the version before, 2: the new version. */
		self::record( 'core', 'updated', self::CORE, $data, sprintf( __( 'Updated WordPress from %1$s to %2$s', 'performant-activity-log' ), $data['old_version'], $data['version'] ) );
	}

	/**
	 * Record a successful install: the item comes from the upgrader's result.
	 *
	 * @param string       $type     plugin or theme.
	 * @param \WP_Upgrader $upgrader The upgrader.
	 */
	private function installed( string $type, \WP_Upgrader $upgrader ): void {
		if ( ! is_array( $upgrader->result ) || is_wp_error( $upgrader->skin->result ) ) {
			return;
		}
		$theme = 'theme' === $type && $upgrader instanceof \Theme_Upgrader ? $upgrader->theme_info() : false;
		$item  = 'plugin' === $type && $upgrader instanceof \Plugin_Upgrader ? $upgrader->plugin_info() : false;
		$item  = $theme instanceof \WP_Theme ? $theme->get_stylesheet() : $item;
		if ( ! is_string( $item ) || '' === $item ) {
			return;
		}
		$header  = self::header( $type, $item );
		$formats = array(
			/* translators: 1: plugin name, 2: version. */
			'plugin' => __( 'Installed plugin %1$s %2$s', 'performant-activity-log' ),
			/* translators: 1: theme name, 2: version. */
			'theme'  => __( 'Installed theme %1$s %2$s', 'performant-activity-log' ),
		);
		self::record( $type, 'installed', $item, $header, sprintf( $formats[ $type ], $header['name'], $header['version'] ) );
	}

	/**
	 * Record one item of an update, when it succeeded.
	 *
	 * @param string $type plugin or theme.
	 * @param string $item The plugin file or the theme's folder.
	 */
	private function updated( string $type, string $item ): void {
		$key  = "{$type}:{$item}";
		$done = isset( $this->done[ $key ] );
		$old  = $this->old[ $key ] ?? '';
		unset( $this->done[ $key ], $this->old[ $key ] );
		if ( ! $done ) {
			return;
		}
		$data    = self::header( $type, $item ) + array( 'old_version' => $old );
		$formats = array(
			/* translators: 1: plugin name, 2: the version before, 3: the new version. */
			'plugin' => __( 'Updated plugin %1$s from %2$s to %3$s', 'performant-activity-log' ),
			/* translators: 1: theme name, 2: the version before, 3: the new version. */
			'theme'  => __( 'Updated theme %1$s from %2$s to %3$s', 'performant-activity-log' ),
		);
		self::record( $type, 'updated', $item, $data, sprintf( $formats[ $type ], $data['name'], $old, $data['version'] ) );
	}

	/**
	 * Record a deletion, when the files were deleted.
	 *
	 * @param string $type    plugin or theme.
	 * @param mixed  $item    The plugin file or the theme's folder.
	 * @param mixed  $deleted Whether the files were deleted.
	 */
	private function deleted( string $type, $item, $deleted ): void {
		$item   = (string) $item;
		$header = $this->deleting[ "{$type}:{$item}" ] ?? array(
			'name'    => $item,
			'version' => '',
		);
		unset( $this->deleting[ "{$type}:{$item}" ] );
		if ( ! $deleted ) {
			return;
		}
		$formats = array(
			/* translators: %s: plugin name. */
			'plugin' => __( 'Deleted plugin %s', 'performant-activity-log' ),
			/* translators: %s: theme name. */
			'theme'  => __( 'Deleted theme %s', 'performant-activity-log' ),
		);
		self::record( $type, 'deleted', $item, $header, sprintf( $formats[ $type ], $header['name'] ) );
	}

	/**
	 * The name and version from a plugin's or theme's header, read from its file (never cached, so an
	 * update's new version is seen). A missing or broken header names the item by its file or folder.
	 *
	 * @param string $type plugin or theme.
	 * @param string $item The plugin file or the theme's folder.
	 * @return array{name: string, version: string}
	 */
	private static function header( string $type, string $item ): array {
		$path    = '';
		$headers = array(
			'name'    => 'plugin' === $type ? 'Plugin Name' : 'Theme Name',
			'version' => 'Version',
		);
		if ( '' !== $item && 0 === validate_file( $item ) ) {
			$path = 'plugin' === $type ? WP_PLUGIN_DIR . '/' . $item : get_theme_root( $item ) . '/' . $item . '/style.css';
		}
		$data = '' !== $path && is_file( $path ) ? get_file_data( $path, $headers, $type ) : array();
		$name = (string) ( $data['name'] ?? '' );
		return array(
			'name'    => '' !== $name ? $name : $item,
			'version' => (string) ( $data['version'] ?? '' ),
		);
	}

	/**
	 * Record an extension or core event.
	 *
	 * @param string               $type    plugin, theme or core.
	 * @param string               $action  The action.
	 * @param string               $item    The plugin file, the theme's folder, or `wordpress`.
	 * @param array<string, mixed> $data    Details.
	 * @param string               $summary The summary.
	 */
	private static function record( string $type, string $action, string $item, array $data, string $summary ): void {
		perflog_record(
			array(
				'type'        => $type,
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => $type,
				'object_id'   => $item,
				'data'        => $data,
			)
		);
	}
}
