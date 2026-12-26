<?php
/**
 * Translation updates: the language packs an upgrader run installed, as `translation` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns the language packs of an update into `translation` events (F11). Core lists every pack in the run's
 * `translations`, failed ones too, so each pack's own result is noted when it is installed
 * (`upgrader_install_package_result`, an array when it succeeded), and only those are recorded once the run
 * ends (`upgrader_process_complete`). The packs' files are never read: the names come from plugin and theme
 * headers, and no query runs on a page load.
 */
final class Translations {

	/** The object ID of core events, as Listeners\Extensions uses. */
	private const CORE = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- an ID, not text.

	/** The pack types this class records. */
	private const TYPES = array( 'core', 'plugin', 'theme' );

	/**
	 * Packs that installed in this run, by "type:slug:language".
	 *
	 * @var array<string, true>
	 */
	private array $installed = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_filter( 'upgrader_install_package_result', array( $this, 'after_install' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'completed' ), 10, 2 );
	}

	/**
	 * A language pack's install finished: note whether it succeeded.
	 *
	 * @param mixed $result     The result, passed through: an array when the pack installed, else an error.
	 * @param mixed $hook_extra What was installed: `language_update`, the pack.
	 * @return mixed
	 */
	public function after_install( $result, $hook_extra = array() ) {
		$pack = is_array( $hook_extra ) ? ( $hook_extra['language_update'] ?? null ) : null;
		if ( is_object( $pack ) && is_array( $result ) ) {
			$this->installed[ self::key( (string) ( $pack->type ?? '' ), (string) ( $pack->slug ?? 'default' ), (string) ( $pack->language ?? '' ) ) ] = true;
		}
		return $result;
	}

	/**
	 * An upgrader run ended: record each pack that installed.
	 *
	 * @param mixed $upgrader   The upgrader, unused.
	 * @param mixed $hook_extra What ran: type `translation`, and the packs it tried.
	 */
	public function completed( $upgrader, $hook_extra = array() ): void {
		if ( ! is_array( $hook_extra ) || 'translation' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}
		foreach ( (array) ( $hook_extra['translations'] ?? array() ) as $pack ) {
			if ( is_array( $pack ) ) {
				$this->record_if_installed( $pack );
			}
		}
		$this->installed = array();
	}

	/**
	 * Record one pack, when it installed in this run.
	 *
	 * @param array<string, mixed> $pack The pack, as the upgrader lists it.
	 */
	private function record_if_installed( array $pack ): void {
		$type     = (string) ( $pack['type'] ?? '' );
		$slug     = (string) ( $pack['slug'] ?? 'default' );
		$language = (string) ( $pack['language'] ?? '' );
		$key      = self::key( $type, $slug, $language );
		if ( ! isset( $this->installed[ $key ] ) || ! in_array( $type, self::TYPES, true ) ) {
			return;
		}
		unset( $this->installed[ $key ] );
		$name = self::name( $type, $slug );
		/* translators: 1: the language's locale, such as de_DE, 2: the plugin, theme or WordPress name. */
		$summary = sprintf( __( 'Updated the %1$s translation of %2$s', 'performant-activity-log' ), $language, $name );
		perflog_record(
			array(
				'type'        => 'translation',
				'action'      => 'updated',
				'summary'     => $summary,
				'object_type' => $type,
				'object_id'   => 'core' === $type ? self::CORE : $slug,
				'data'        => array(
					'language' => $language,
					'type'     => $type,
					'version'  => (string) ( $pack['version'] ?? '' ),
				),
			)
		);
	}

	/**
	 * The name shown for a pack: the plugin's or theme's header name, else its slug; WordPress for core.
	 *
	 * @param string $type core, plugin or theme.
	 * @param string $slug The plugin's or theme's slug.
	 * @return string
	 */
	private static function name( string $type, string $slug ): string {
		if ( 'core' === $type ) {
			return 'WordPress';
		}
		if ( 0 !== validate_file( $slug ) ) {
			return $slug;
		}
		$file = 'plugin' === $type ? WP_PLUGIN_DIR . "/{$slug}/{$slug}.php" : get_theme_root() . "/{$slug}/style.css";
		if ( ! is_file( $file ) ) {
			return $slug;
		}
		$header = get_file_data( $file, array( 'name' => 'plugin' === $type ? 'Plugin Name' : 'Theme Name' ), $type );
		return '' !== (string) $header['name'] ? (string) $header['name'] : $slug;
	}

	/**
	 * The key of a pack in the installed set.
	 *
	 * @param string $type     core, plugin or theme.
	 * @param string $slug     The plugin's or theme's slug, or `default` for core.
	 * @param string $language The locale.
	 * @return string
	 */
	private static function key( string $type, string $slug, string $language ): string {
		return "{$type}:{$slug}:{$language}";
	}
}
