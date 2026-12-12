<?php
/**
 * Replaces secret values with a fixed marker before an event is buffered (SPEC §5.1).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Pure functions: no hooks of its own, no database. The lists are public (readme FAQ) and
 * extensible through the perflog_sensitive_patterns and perflog_sensitive_options filters.
 * Masking too much is accepted; masking too little is not.
 */
final class Masker {

	public const MASK = '[masked]';

	/** Key fragments that mark a value as secret, matched case-insensitively anywhere in the key. */
	private const PATTERNS = array( 'password', 'passwd', 'pwd', 'secret', 'token', 'key', 'nonce', 'salt', 'credential', 'authorization', 'cookie', 'session' );

	/** WordPress's known sensitive names, matched case-insensitively and exactly. */
	private const OPTIONS = array( 'user_pass', 'user_activation_key', 'mailserver_login', 'mailserver_pass', 'recovery_keys', '_application_passwords', 'session_tokens' );

	/** Values shaped like a credential, whatever their key. */
	private const SECRET_SHAPES = array(
		'/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/',
		'/(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/',
		'/(?<![A-Za-z0-9])(?:sk_live_|sk_test_|rk_live_|ghp_|github_pat_|xoxb-|xoxp-|AKIA)[A-Za-z0-9_-]{8,}/',
	);

	/** Deeper than this is masked whole: it also stops self-referencing arrays. */
	private const MAX_DEPTH = 32;

	/**
	 * Whether a key's value must never be logged.
	 *
	 * @param string $key Option name, field name or array key.
	 * @return bool
	 */
	public static function is_sensitive_key( string $key ): bool {
		$key = strtolower( $key );
		if ( in_array( $key, self::lowercase( (array) apply_filters( 'perflog_sensitive_options', self::OPTIONS ) ), true ) ) {
			return true;
		}
		foreach ( self::lowercase( (array) apply_filters( 'perflog_sensitive_patterns', self::PATTERNS ) ) as $pattern ) {
			if ( '' !== $pattern && str_contains( $key, $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a value is shaped like a credential: a PEM private key, a JWT or a known API key prefix.
	 *
	 * @param string $value Any string.
	 * @return bool
	 */
	public static function looks_secret( string $value ): bool {
		foreach ( self::SECRET_SHAPES as $shape ) {
			if ( preg_match( $shape, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The value as it may be logged.
	 *
	 * @param string $key   The value's key.
	 * @param mixed  $value Any value.
	 * @return mixed The marker, a masked copy, or the value unchanged.
	 */
	public static function mask_value( string $key, $value ) {
		return self::mask( $key, $value, 0 );
	}

	/**
	 * A copy of the data, same shape, with secret values replaced at any depth.
	 *
	 * @param array<array-key, mixed> $data Event data.
	 * @return array<array-key, mixed>
	 */
	public static function mask_array( array $data ): array {
		return self::mask_children( $data, 0 );
	}

	/**
	 * Mask one keyed value.
	 *
	 * @param string $key   The value's key.
	 * @param mixed  $value Any value.
	 * @param int    $depth Nesting depth.
	 * @return mixed
	 */
	private static function mask( string $key, $value, int $depth ) {
		if ( self::is_sensitive_key( $key ) || $depth > self::MAX_DEPTH ) {
			return self::MASK;
		}
		if ( is_object( $value ) ) {
			// Objects are logged as their public properties, so mask those.
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			return self::mask_children( $value, $depth + 1 );
		}
		if ( is_string( $value ) ) {
			return self::mask_string( $value, $depth );
		}
		return $value;
	}

	/**
	 * Mask each entry of an array.
	 *
	 * @param array<array-key, mixed> $data  Array to mask.
	 * @param int                     $depth Nesting depth.
	 * @return array<array-key, mixed>
	 */
	private static function mask_children( array $data, int $depth ): array {
		$masked = array();
		foreach ( $data as $key => $value ) {
			$masked[ $key ] = self::mask( (string) $key, $value, $depth );
		}
		return $masked;
	}

	/**
	 * Mask a string under an ordinary key: JSON is masked inside, serialized PHP is summarised, the rest is checked for credential shapes.
	 *
	 * @param string $value String value.
	 * @param int    $depth Nesting depth.
	 * @return string
	 */
	private static function mask_string( string $value, int $depth ): string {
		// Never unserialize: it can run code (object injection) and the contents may hold secrets.
		if ( is_serialized( $value ) ) {
			return sprintf( '[serialized value, %d bytes]', strlen( $value ) );
		}
		$json = self::decode_json( $value );
		if ( null !== $json ) {
			return (string) wp_json_encode( self::mask_children( $json, $depth + 1 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		return self::looks_secret( $value ) ? self::MASK : $value;
	}

	/**
	 * The decoded array when the string is a JSON object or array, else null.
	 *
	 * @param string $value String value.
	 * @return array<array-key, mixed>|null
	 */
	private static function decode_json( string $value ): ?array {
		$trimmed = ltrim( $value );
		if ( '' === $trimmed || ( '{' !== $trimmed[0] && '[' !== $trimmed[0] ) ) {
			return null;
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Lower-case each string entry of a filtered list, dropping anything else.
	 *
	 * @param array<mixed> $items Filtered list.
	 * @return string[]
	 */
	private static function lowercase( array $items ): array {
		$strings = array_filter( $items, 'is_string' );
		return array_map( 'strtolower', $strings );
	}
}
