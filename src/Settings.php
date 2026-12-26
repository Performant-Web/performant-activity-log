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
 * option is autoloaded (a few dozen bytes, plus any ignored names), so reading it costs no query; on multisite it is a
 * network option, read only where it is needed. No hooks.
 */
final class Settings {

	public const OPTION = 'perflog_settings';

	/** The "IP addresses" choices (F4, §11 decision 2): stored in full, anonymised, or not at all. */
	public const IP_FULL       = 0;
	public const IP_ANONYMISED = 1;
	public const IP_NONE       = 2;

	/**
	 * Each setting's default (SPEC §6 F2, F3, §10, §11 decision 1). A switch is 0 (off) or 1 (on).
	 */
	public const DEFAULTS = array(
		'retention_days'   => 60,
		'max_rows'         => 10000,
		'dashboard_widget' => 0,
		'ignored_options'  => array(),
		'recorded_options' => array(),
		'ip_addresses'     => self::IP_FULL,
		'weekly_summary'   => 0,
		'summary_email'    => '',
		'keep_log'         => 0,
	);

	/** The weekly summary's address is at most this long (F8). */
	public const MAX_EMAIL = 100;

	/** At most this many ignored option names are kept (#49). */
	public const MAX_IGNORED = 200;

	/** One ignored option name: an option name, where `*` matches any run of characters. */
	public const IGNORED_NAME = '/^[a-z0-9_\-*.]{1,191}$/';

	/** The settings that are lists of option names. */
	private const NAME_LISTS = array( 'ignored_options', 'recorded_options' );

	/**
	 * Each setting's accepted range, inclusive.
	 */
	public const BOUNDS = array(
		'retention_days'   => array( 1, 3650 ),
		'max_rows'         => array( 1000, 1000000 ),
		'dashboard_widget' => array( 0, 1 ),
		'ip_addresses'     => array( self::IP_FULL, self::IP_NONE ),
		'weekly_summary'   => array( 0, 1 ),
		'keep_log'         => array( 0, 1 ),
	);

	/**
	 * Every setting, valid, with the defaults filling in what is missing or broken.
	 *
	 * @return array{retention_days: int, max_rows: int, dashboard_widget: int, ignored_options: list<string>, recorded_options: list<string>, ip_addresses: int, weekly_summary: int, summary_email: string, keep_log: int}
	 */
	public static function all(): array {
		$stored = is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$values = self::DEFAULTS;
		foreach ( array_keys( self::BOUNDS ) as $key ) {
			$values[ $key ] = self::parse( $key, $stored[ $key ] ?? null ) ?? self::DEFAULTS[ $key ];
		}
		foreach ( self::NAME_LISTS as $key ) {
			$values[ $key ] = self::names( is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array() )[0];
		}
		$values['summary_email'] = self::email( $stored['summary_email'] ?? null ) ?? '';
		return $values;
	}

	/**
	 * One number setting.
	 *
	 * @param string $key A key of BOUNDS.
	 */
	public static function get( string $key ): int {
		$value = self::all()[ $key ] ?? 0;
		return is_int( $value ) ? $value : 0;
	}

	/**
	 * The option names and patterns the log skips, on top of the built-in rule.
	 *
	 * @return list<string>
	 */
	public static function ignored_options(): array {
		return self::all()['ignored_options'];
	}

	/**
	 * The option names and patterns the log is narrowed to; empty means every setting not ignored.
	 *
	 * @return list<string>
	 */
	public static function recorded_options(): array {
		return self::all()['recorded_options'];
	}

	/**
	 * Where the weekly summary goes: the saved address, or the admin email when none is saved. On
	 * multisite the settings are network-wide, so that is the network's admin email.
	 */
	public static function summary_address(): string {
		$saved = self::all()['summary_email'];
		if ( '' !== $saved ) {
			return $saved;
		}
		$admin = is_multisite() ? get_site_option( 'admin_email' ) : get_option( 'admin_email' );
		return is_string( $admin ) ? $admin : '';
	}

	/**
	 * Whether an option name is on the ignored list: a whole-name match, `*` matching any run.
	 *
	 * @param string $name An option name.
	 */
	public static function ignores_option( string $name ): bool {
		return self::matches( self::ignored_options(), $name );
	}

	/**
	 * Whether an option name may be recorded: the "Only record" list is empty, or matches it.
	 *
	 * @param string $name An option name.
	 */
	public static function records_option( string $name ): bool {
		$list = self::recorded_options();
		return array() === $list || self::matches( $list, $name );
	}

	/**
	 * Whether one of these patterns matches the whole name, `*` matching any run.
	 *
	 * @param array<int, string> $patterns Names and patterns.
	 * @param string             $name     An option name.
	 */
	private static function matches( array $patterns, string $name ): bool {
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( '/^' . str_replace( '\\*', '.*', preg_quote( $pattern, '/' ) ) . '$/', $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One setting, without a query on a single site when the settings were never saved: they are
	 * then not among the autoloaded options (update() always autoloads), and get_option() would spend
	 * a query finding that out (SPEC §8). On multisite this is get().
	 *
	 * @param string $key A key of DEFAULTS.
	 */
	public static function get_cheaply( string $key ): int {
		if ( ! is_multisite() && ! array_key_exists( self::OPTION, wp_load_alloptions() ) ) {
			$default = self::DEFAULTS[ $key ] ?? 0;
			return is_int( $default ) ? $default : 0;
		}
		return self::get( $key );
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
		foreach ( self::NAME_LISTS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$lines                     = is_string( $input[ $key ] ) ? (array) preg_split( '/\R/', $input[ $key ] ) : array();
			[ $names, $dropped, $cut ] = self::names( $lines );
			$values[ $key ]            = $names;
			if ( $dropped > 0 || $cut ) {
				$errors[ $key ] = self::names_error( $key, $dropped, $cut );
			}
		}
		if ( array_key_exists( 'summary_email', $input ) ) {
			$email = self::email( $input['summary_email'] );
			if ( null === $email ) {
				$errors['summary_email'] = __( "Weekly summary address: enter one email address, or leave it empty to use the site's admin email. It stays as it was.", 'performant-activity-log' );
			} else {
				$values['summary_email'] = $email;
			}
		}
		foreach ( array_keys( self::BOUNDS ) as $key ) {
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
	 * A value as one email address of at most MAX_EMAIL characters, trimmed, or '' for none; null
	 * when it is neither.
	 *
	 * @param mixed $value A stored or submitted value.
	 */
	private static function email( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$email = sanitize_email( $value );
		return strlen( $email ) <= self::MAX_EMAIL && is_email( $email ) ? $email : null;
	}

	/**
	 * The valid, distinct names among these lines, trimmed, the first MAX_IGNORED of them; how many
	 * non-empty lines were not valid; and whether valid names past the limit were cut.
	 *
	 * @param array<mixed> $lines Stored or submitted lines.
	 * @return array{0: list<string>, 1: int, 2: bool}
	 */
	private static function names( array $lines ): array {
		$names   = array();
		$dropped = 0;
		foreach ( $lines as $line ) {
			$line = is_string( $line ) ? trim( $line ) : null;
			if ( '' === $line ) {
				continue;
			}
			if ( null === $line || 1 !== preg_match( self::IGNORED_NAME, $line ) ) {
				++$dropped;
				continue;
			}
			$names[ $line ] = true;
		}
		$names = array_keys( $names );
		return array( array_map( 'strval', array_slice( $names, 0, self::MAX_IGNORED ) ), $dropped, count( $names ) > self::MAX_IGNORED );
	}

	/**
	 * The message for names that were not saved.
	 *
	 * @param string $key     A key of NAME_LISTS.
	 * @param int    $dropped Lines that were not valid.
	 * @param bool   $cut     Whether names past the limit were cut.
	 */
	private static function names_error( string $key, int $dropped, bool $cut ): string {
		$field    = 'recorded_options' === $key ? __( 'Only record these settings', 'performant-activity-log' ) : __( 'Ignored settings', 'performant-activity-log' );
		$messages = array();
		if ( $dropped > 0 ) {
			$messages[] = sprintf(
				/* translators: 1: field name, 2: number of lines. */
				_n( '%1$s: %2$s line was not saved. Use 1 to 191 characters of a-z, 0-9, _, -, . and *, one name per line.', '%1$s: %2$s lines were not saved. Use 1 to 191 characters of a-z, 0-9, _, -, . and *, one name per line.', $dropped, 'performant-activity-log' ),
				$field,
				number_format_i18n( $dropped )
			);
		}
		if ( $cut ) {
			/* translators: 1: field name, 2: the most names kept. */
			$messages[] = sprintf( __( '%1$s: only the first %2$s names are kept.', 'performant-activity-log' ), $field, number_format_i18n( self::MAX_IGNORED ) );
		}
		return implode( ' ', $messages );
	}

	/**
	 * The message for a value that was not saved.
	 *
	 * @param string $key  A key of BOUNDS.
	 * @param int    $kept The value kept.
	 */
	private static function error( string $key, int $kept ): string {
		if ( 'ip_addresses' === $key ) {
			return __( 'IP addresses: the choice was not understood. It stays as it was.', 'performant-activity-log' );
		}
		if ( 'keep_log' === $key ) {
			return $kept
				? __( 'Keep the activity log when the plugin is deleted: the value was not understood. It stays on.', 'performant-activity-log' )
				: __( 'Keep the activity log when the plugin is deleted: the value was not understood. It stays off.', 'performant-activity-log' );
		}
		if ( 'weekly_summary' === $key ) {
			return $kept
				? __( 'Email a weekly summary: the value was not understood. It stays on.', 'performant-activity-log' )
				: __( 'Email a weekly summary: the value was not understood. It stays off.', 'performant-activity-log' );
		}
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
