<?php
/**
 * Masks values shaped like a key, whatever the name of the field that holds them (SPEC §7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Pure functions: no hooks of its own, no query. Masker judges a name; this judges the value, for
 * settings history (F19). Masking too much is accepted; masking too little is not.
 */
final class ValueMasker {

	/** A shorter string, or one with whitespace, is never a key. */
	private const MIN_LENGTH = 20;

	/** Hexadecimal, base64 and base64url need this many characters to count. */
	private const LONG_LENGTH = 32;

	/** Deeper than this is left to Masker's own depth rule. */
	private const MAX_DEPTH = 32;

	/**
	 * Whether a value is shaped like a credential.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function looks_like_secret( $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) < self::MIN_LENGTH || preg_match( '/\s/', $value ) ) {
			return false;
		}
		if ( self::is_near_miss( $value ) ) {
			return false;
		}
		return self::has_key_shape( $value ) || self::matches_added_pattern( $value );
	}

	/**
	 * A copy of the value with every key-shaped string replaced by the mask, at any depth.
	 *
	 * @param mixed $value Any value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	public static function mask( $value, int $depth = 0 ) {
		if ( is_array( $value ) ) {
			if ( $depth > self::MAX_DEPTH ) {
				return Masker::MASK;
			}
			$masked = array();
			foreach ( $value as $key => $child ) {
				$masked[ $key ] = self::mask( $child, $depth + 1 );
			}
			return $masked;
		}
		return self::looks_like_secret( $value ) ? Masker::MASK : $value;
	}

	/**
	 * Strings that look like keys but are not: a canonical UUID and a path.
	 *
	 * @param string $value A string.
	 * @return bool
	 */
	private static function is_near_miss( string $value ): bool {
		if ( preg_match( '/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/', $value ) ) {
			return true;
		}
		$starts_like_path = preg_match( '#^(?:/|\./|~/|[A-Za-z]:\\\\)#', $value );
		return $starts_like_path && preg_match_all( '#[/\\\\]#', $value ) >= 2;
	}

	/**
	 * Whether the whole string is a JWT, hexadecimal, base64 or base64url.
	 *
	 * @param string $value A string of at least the minimum length, without whitespace.
	 * @return bool
	 */
	private static function has_key_shape( string $value ): bool {
		if ( preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $value ) ) {
			return true;
		}
		if ( strlen( $value ) < self::LONG_LENGTH ) {
			return false;
		}
		if ( preg_match( '/^[0-9A-Fa-f]+$/', $value ) ) {
			return true;
		}
		$base64 = preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $value ) || preg_match( '/^[A-Za-z0-9_-]+$/', $value );
		return $base64 && preg_match( '/[A-Za-z]/', $value ) && preg_match( '/[0-9]/', $value );
	}

	/**
	 * Whether a pattern added through the perflog_sensitive_value_patterns filter matches.
	 *
	 * @param string $value A string.
	 * @return bool
	 */
	private static function matches_added_pattern( string $value ): bool {
		foreach ( (array) apply_filters( 'perflog_sensitive_value_patterns', array() ) as $pattern ) {
			// An invalid pattern is skipped without a warning.
			if ( is_string( $pattern ) && '' !== $pattern && 1 === @preg_match( $pattern, $value ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return true;
			}
		}
		return false;
	}
}
