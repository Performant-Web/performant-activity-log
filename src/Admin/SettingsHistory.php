<?php
/**
 * Settings history (F19): the history view of one setting, a Log tab filter.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

/**
 * `tools.php?page=perflog&tab=log&history=<option>` is the Log tab filtered to `object_type`
 * `option` and `object_id` the name (the indexed pair). This class reads and builds that URL and
 * says when a row gets the History link; LogFilters applies the filter, LogTable prints the rows.
 * The restore parts come later.
 */
final class SettingsHistory {

	public const ARG = 'history';

	/**
	 * The option name in a request, or '' when the value is missing or not 1 to 191 characters.
	 *
	 * @param array<string, mixed> $request Unslashed GET parameters.
	 */
	public static function option_from( array $request ): string {
		$value = $request[ self::ARG ] ?? null;
		if ( ! is_string( $value ) ) {
			return '';
		}
		$name   = sanitize_text_field( $value );
		$length = mb_strlen( $name );
		return $length >= 1 && $length <= 191 ? $name : '';
	}

	/**
	 * The history view's URL for an option. Not escaped.
	 *
	 * @param string $option Option name.
	 */
	public static function url( string $option ): string {
		return LogFilters::url(
			array(
				'tab'     => 'log',
				self::ARG => $option,
			)
		);
	}

	/**
	 * Whether a row is a setting's event, which gets a History link.
	 *
	 * @param array<string, mixed> $row Event.
	 */
	public static function has_history( array $row ): bool {
		return 'setting' === (string) $row['type'] && 'option' === (string) $row['object_type'] && '' !== (string) $row['object_id'];
	}
}
