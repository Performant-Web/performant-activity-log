<?php
/**
 * The plugin's settings: defaults, validation, reading and saving (CORE C2).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * One option, `perflog_settings`, an array of typed values. A missing or broken option, or a broken
 * value in it, reads as the default; nothing is written until the user saves. On a single site the
 * option is autoloaded (a few dozen bytes), so reading it costs no query; on multisite it is a
 * network option, read only where it is needed. No hooks.
 */
final class Settings {

	public const OPTION = 'perflog_settings';

	/**
	 * Each setting's default (SPEC §6 F2, F3, §11 decision 1). A switch is 0 (off) or 1 (on).
	 */
	public const DEFAULTS = array(
		'retention_days'   => 60,
		'max_rows'         => 10000,
		'dashboard_widget' => 0,
	);

	/**
	 * Each setting's accepted range, inclusive.
	 */
	public const BOUNDS = array(
		'retention_days'   => array( 1, 3650 ),
		'max_rows'         => array( 1000, 1000000 ),
		'dashboard_widget' => array( 0, 1 ),
	);

	/**
	 * Every setting, valid, with the defaults filling in what is missing or broken.
	 *
	 * @return array{retention_days: int, max_rows: int, dashboard_widget: int}
	 */
	public static function all(): array {
		$stored = is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$values = self::DEFAULTS;
		foreach ( self::DEFAULTS as $key => $default ) {
			$value          = self::parse( $key, $stored[ $key ] ?? null );
			$values[ $key ] = null === $value ? $default : $value;
		}
		return $values;
	}

	/**
	 * One setting.
	 *
	 * @param string $key A key of DEFAULTS.
	 */
	public static function get( string $key ): int {
		return self::all()[ $key ] ?? 0;
	}

	/**
	 * Validate the submitted values and save the valid ones; an invalid or missing field keeps its
	 * saved value. Capability checks are the caller's.
	 *
	 * @param array<string, mixed> $input Submitted values, unslashed.
	 * @return array<string, string> Error messages, keyed by the field that was not saved.
	 */
	public static function update( array $input ): array {
		$values = self::all();
		$errors = array();
		foreach ( array_keys( self::DEFAULTS ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = self::parse( $key, $input[ $key ] );
			if ( null === $value ) {
				$errors[ $key ] = self::error( $key, $values[ $key ] );
				continue;
			}
			$values[ $key ] = $value;
		}
		if ( is_multisite() ) {
			update_site_option( self::OPTION, $values );
		} else {
			update_option( self::OPTION, $values, true );
		}
		return $errors;
	}

	/**
	 * A value as a whole number inside the setting's bounds, or null.
	 *
	 * @param string $key   A key of BOUNDS.
	 * @param mixed  $value A stored or submitted value.
	 */
	private static function parse( string $key, $value ): ?int {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{1,9}$/', trim( $value ) ) ) {
			return null;
		}
		[ $min, $max ] = self::BOUNDS[ $key ];
		$number        = (int) trim( $value );
		return $number >= $min && $number <= $max ? $number : null;
	}

	/**
	 * The message for a value that was not saved.
	 *
	 * @param string $key  A key of BOUNDS.
	 * @param int    $kept The value kept.
	 */
	private static function error( string $key, int $kept ): string {
		if ( 'dashboard_widget' === $key ) {
			return $kept
				? __( 'Show recent activity on the Dashboard: the value was not understood. It stays on.', 'performant-activity-log' )
				: __( 'Show recent activity on the Dashboard: the value was not understood. It stays off.', 'performant-activity-log' );
		}
		[ $min, $max ] = self::BOUNDS[ $key ];
		$message       = 'retention_days' === $key
			/* translators: 1: smallest number of days, 2: largest, 3: the number of days kept. */
			? __( 'Keep events for: enter a whole number from %1$s to %2$s days. It stays at %3$s.', 'performant-activity-log' )
			/* translators: 1: smallest number of events, 2: largest, 3: the number of events kept. */
			: __( 'Keep at most: enter a whole number from %1$s to %2$s events. It stays at %3$s.', 'performant-activity-log' );
		return sprintf( $message, number_format_i18n( $min ), number_format_i18n( $max ), number_format_i18n( $kept ) );
	}
}
