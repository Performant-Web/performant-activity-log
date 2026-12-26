<?php
/**
 * Copy diagnostics: a plain-text block the user pastes into a support request (CORE C8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Builds the facts only when called (the block, and `SiteHealth`'s section from the same facts):
 * no hooks, at most four queries (the table check, the count with the oldest and newest `ts`,
 * our last 20 overflow events); the last prune comes from `Pruner::status()`, an autoloaded
 * option, so it adds none. Nothing personal: no user,
 * email, IP, user agent, other event's summary or object, and no URL but the home URL's scheme
 * and host. English on purpose: it is read by support.
 */
final class Diagnostics {

	/**
	 * Each setting's label as on the settings screen, in English. A setting missing here is
	 * listed by its key, so a new one is never left out.
	 */
	private const SETTING_LABELS = array(
		'retention_days'   => 'Keep events for',
		'max_rows'         => 'Keep at most',
		'dashboard_widget' => 'Show recent activity on the Dashboard',
		'ip_addresses'     => 'IP addresses',
		'ignored_options'  => 'Ignored settings',
		'recorded_options' => 'Only record these settings',
		'weekly_summary'   => 'Weekly summary',
		'summary_email'    => 'Weekly summary address',
	);

	/** The unit after a number setting, as on the settings screen. */
	private const SETTING_UNITS = array(
		'retention_days' => 'days',
		'max_rows'       => 'events',
	);

	/** The "IP addresses" choices. */
	private const IP_CHOICES = array(
		Settings::IP_FULL       => 'stored in full',
		Settings::IP_ANONYMISED => 'anonymised',
		Settings::IP_NONE       => 'not stored',
	);

	/**
	 * The block: each section's facts as `Label: value` lines under `### Section`.
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::facts() as $heading => $facts ) {
			$lines[] = '### ' . $heading;
			foreach ( $facts as $fact ) {
				$lines[] = $fact[0] . ': ' . $fact[1];
			}
			$lines[] = '';
		}
		return implode( "\n", $lines );
	}

	/**
	 * The same facts, structured: section heading => list of [label, value]. A label repeats
	 * where the fact does (`Plugin`, `System event`, `Problem`).
	 *
	 * @return array<string, array<int, array{0: string, 1: string}>>
	 */
	public static function facts(): array {
		$exists   = Store::exists();
		$problems = self::problems( $exists );

		return array(
			'WordPress'               => self::wordpress(),
			'Performant Activity Log' => self::plugin( $exists ),
			'Plugins'                 => self::plugins(),
			'Problems'                => array() === $problems ? array( array( 'Problems', 'none found' ) ) : $problems,
		);
	}

	/**
	 * WordPress, PHP, database and web server.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function wordpress(): array {
		global $wpdb;
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home     = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return array(
			array( 'WordPress', get_bloginfo( 'version' ) ),
			array( 'PHP', PHP_VERSION ),
			array( 'Database', self::clean( (string) $wpdb->db_server_info() ) . ' (' . $wpdb->db_version() . ')' ),
			array( 'Web server', '' === $software ? 'unknown' : self::clean( $software ) ),
			array( 'Multisite', self::yes_no( is_multisite() ) ),
			array( 'Object cache drop-in', self::yes_no( file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) ),
			array( 'Site', $home ),
		);
	}

	/**
	 * This plugin: versions, the table, the last prune, settings and our recent system events.
	 *
	 * @param bool $exists Whether the table exists.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function plugin( bool $exists ): array {
		$lines = array(
			array( 'Version', PERFLOG_VERSION ),
			array( 'DB version', self::stored_db_version() . ' (code ' . Store::DB_VERSION . ')' ),
			array( 'Table', $exists ? 'exists' : 'missing' ),
		);
		if ( $exists ) {
			array_push( $lines, ...self::table_lines() );
		}
		$lines[] = array( 'Last prune', self::last_prune() );
		array_push( $lines, ...self::settings() );
		if ( $exists ) {
			array_push( $lines, ...self::system_events() );
		}
		return $lines;
	}

	/**
	 * Every setting `Settings` defines, in its order, by its label on the settings screen and its
	 * effective value, "(default)" after a default one. A list shows only its count: an ignored
	 * option name can identify another plugin's data.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function settings(): array {
		$lines = array();
		foreach ( self::setting_values() as $key => $value ) {
			$default = Settings::DEFAULTS[ $key ] ?? null;
			$label   = self::SETTING_LABELS[ $key ] ?? ucfirst( str_replace( '_', ' ', (string) $key ) );
			$lines[] = array( $label, self::setting_value( (string) $key, $value ) . ( $value === $default ? ' (default)' : '' ) );
		}
		return $lines;
	}

	/**
	 * The effective settings. On a single site, settings never saved are not among the autoloaded
	 * options, and get_option() would spend a query finding that out: they are the defaults.
	 *
	 * @return array<string, mixed>
	 */
	private static function setting_values(): array {
		if ( ! is_multisite() && ! array_key_exists( Settings::OPTION, wp_load_alloptions() ) ) {
			return Settings::DEFAULTS;
		}
		return Settings::all();
	}

	/**
	 * One setting's value as text: a number with its unit, a switch as yes or no, the IP choice by
	 * name, a list by its count, the summary address only as whether one is set (it is personal).
	 *
	 * @param string $key   A key of Settings::DEFAULTS.
	 * @param mixed  $value Its value.
	 */
	private static function setting_value( string $key, $value ): string {
		if ( is_array( $value ) ) {
			return count( $value ) . ( 1 === count( $value ) ? ' name' : ' names' );
		}
		if ( 'summary_email' === $key ) {
			return '' === $value ? 'admin email' : 'custom';
		}
		if ( 'ip_addresses' === $key ) {
			return self::IP_CHOICES[ $value ] ?? 'unknown';
		}
		if ( array( 0, 1 ) === ( Settings::BOUNDS[ $key ] ?? null ) ) {
			return self::yes_no( 1 === $value );
		}
		$unit = self::SETTING_UNITS[ $key ] ?? '';
		return is_scalar( $value ) ? trim( $value . ' ' . $unit ) : 'unknown';
	}

	/**
	 * Row count, oldest and newest event, in one query.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function table_lines(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live read is the point.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS total, MIN(ts) AS oldest, MAX(ts) AS newest FROM %i', Store::table() ), ARRAY_A );
		$row = is_array( $row ) ? $row : array();

		return array(
			array( 'Rows', (string) (int) ( $row['total'] ?? 0 ) ),
			array( 'Oldest', self::time( $row['oldest'] ?? null ) ),
			array( 'Newest', self::time( $row['newest'] ?? null ) ),
		);
	}

	/**
	 * What the last good prune did, from `Pruner::status()` (no query). The prune runs on the main
	 * site only (SPEC §7 `Pruner`), so another site of a network points there.
	 */
	private static function last_prune(): string {
		if ( ! is_main_site() ) {
			return 'main site only';
		}
		$status = Pruner::status();
		if ( null === $status ) {
			return 'not yet';
		}
		$oldest = '' === $status['oldest'] ? 'none' : substr( $status['oldest'], 0, 10 ) . ' UTC';
		return sprintf( '%s UTC, deleted %d, %d rows, oldest %s', gmdate( 'Y-m-d H:i:s', $status['last_run'] ), $status['deleted'], $status['rows'], self::clean( $oldest ) );
	}

	/**
	 * Our last 20 overflow events, time and summary only. The prune records no event (SPEC §7
	 * `Pruner`, Must never 5): `last_prune()` reports it: another plugin's
	 * `system` event may hold anything, so it is left out.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function system_events(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live read is the point.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT ts, summary FROM %i WHERE type = %s AND action = %s ORDER BY ts DESC, id DESC LIMIT 20', Store::table(), 'system', 'overflow' ), ARRAY_A );
		$lines = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$lines[] = array( 'System event', self::time( $row['ts'] ) . ', ' . self::clean( (string) $row['summary'] ) );
		}
		return array() === $lines ? array( array( 'System events', 'none' ) ) : $lines;
	}

	/**
	 * WooCommerce, the theme and the active plugins: names and versions only.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function plugins(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$theme = wp_get_theme();
		$lines = array(
			array( 'WooCommerce', defined( 'WC_VERSION' ) ? self::clean( (string) constant( 'WC_VERSION' ) ) : 'not active' ),
			array( 'Theme', self::clean( (string) $theme->get( 'Name' ) ) . ' ' . self::clean( (string) $theme->get( 'Version' ) ) ),
		);

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$installed = get_plugins();
		foreach ( array_unique( $active ) as $file ) {
			if ( isset( $installed[ $file ] ) ) {
				$lines[] = array( 'Plugin', self::clean( $installed[ $file ]['Name'] ) . ' ' . self::clean( $installed[ $file ]['Version'] ) );
			}
		}
		return $lines;
	}

	/**
	 * Detected problems, each with its cause.
	 *
	 * @param bool $exists Whether the table exists.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function problems( bool $exists ): array {
		$problems = array();
		if ( ! $exists ) {
			$problems[] = array( 'Problem', 'the log table is missing, so no events are recorded. Repair on Tools > Activity Log creates it.' );
		}
		$stored = self::stored_db_version();
		if ( version_compare( $stored, Store::DB_VERSION, '<' ) ) {
			$problems[] = array( 'Problem', 'the database version ' . $stored . ' is behind ' . Store::DB_VERSION . ', so the table upgrade has not run or failed. Repair on Tools > Activity Log runs it.' );
		}
		return $problems;
	}

	/**
	 * The stored schema version, or "none".
	 */
	private static function stored_db_version(): string {
		$stored = get_site_option( Store::VERSION_OPTION );
		return is_scalar( $stored ) && '' !== (string) $stored ? self::clean( (string) $stored ) : 'none';
	}

	/**
	 * A stored UTC time, or "none".
	 *
	 * @param mixed $ts The `ts` value.
	 */
	private static function time( $ts ): string {
		return is_string( $ts ) && '' !== $ts ? $ts . ' UTC' : 'none';
	}

	/**
	 * One line of text: no line breaks, no tags.
	 *
	 * @param string $text Text.
	 */
	private static function clean( string $text ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
	}

	/**
	 * "yes" or "no".
	 *
	 * @param bool $value Value.
	 */
	private static function yes_no( bool $value ): string {
		return $value ? 'yes' : 'no';
	}
}
