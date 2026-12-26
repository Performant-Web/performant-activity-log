<?php
/**
 * Puts a setting back to the value a `setting` event recorded (F19).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

use Performant\ActivityLog\Listeners\Settings as SettingsListener;

/**
 * The restore rules and the write; no hooks, no screen (Admin\SettingsHistory calls it). The write
 * is an ordinary option write, so Listeners\Settings records it as a `setting` event, marked with
 * `data.restored_from`, which can be restored in turn.
 */
final class SettingRestore {

	/** Stands for an option that does not exist, where `null` could be its value. */
	private const ABSENT = "\0perflog-absent";

	/**
	 * Why this event can't be restored, or null when it can. Reads the log and the option; writes nothing.
	 *
	 * @param array<string, mixed> $event A row as Store::query() gives it.
	 */
	public static function can_restore( array $event ): ?string {
		$data   = is_array( $event['data'] ?? null ) ? $event['data'] : array();
		$option = (string) ( $event['object_id'] ?? '' );
		if ( 'setting' !== ( $event['type'] ?? '' ) || ! in_array( $event['action'] ?? '', array( 'updated', 'deleted' ), true ) || '' === $option ) {
			return __( "This change can't be restored.", 'performant-activity-log' );
		}
		if ( Recorder::is_churn( $option ) || Settings::ignores_option( $option ) || ! Settings::records_option( $option ) ) {
			return __( 'This setting is not recorded.', 'performant-activity-log' );
		}
		$value = self::value_to_restore( $event );
		if ( null === $value ) {
			return __( "The earlier value was not recorded, so it can't be restored.", 'performant-activity-log' );
		}
		$sides = array( $data['old'] ?? null, $data['new'] ?? null, $value[0] );
		if ( array() !== array_filter( $sides, array( self::class, 'is_masked' ) ) ) {
			return __( "This value was masked, so it can't be restored.", 'performant-activity-log' );
		}
		if ( array() !== array_filter( $sides, array( self::class, 'is_cut' ) ) ) {
			return __( "This value was too large to keep, so it can't be restored.", 'performant-activity-log' );
		}
		// Stored as JSON, an object came back as an array: writing that over an object would change its type.
		if ( is_object( self::current( $option, self::is_network( $event ) ) ) ) {
			return __( "This setting holds an object, so it can't be restored.", 'performant-activity-log' );
		}
		return null;
	}

	/**
	 * What the confirmation screen shows: the current value and the one to restore, or why not.
	 *
	 * @param int $event_id The event's ID.
	 * @return array{error: string, option: string, current: mixed, value: mixed, hash: string}
	 */
	public static function preview( int $event_id ): array {
		$none  = array(
			'error'   => '',
			'option'  => '',
			'current' => null,
			'value'   => null,
			'hash'    => '',
		);
		$event = self::event( $event_id );
		if ( null === $event ) {
			return array( 'error' => __( 'This change is no longer in the log.', 'performant-activity-log' ) ) + $none;
		}
		$network = self::is_network( $event );
		$option  = (string) $event['object_id'];
		$none    = array( 'option' => $option ) + $none;
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			return array( 'error' => __( 'You are not allowed to restore this setting.', 'performant-activity-log' ) ) + $none;
		}
		$reason = self::can_restore( $event );
		if ( null !== $reason ) {
			return array( 'error' => $reason ) + $none;
		}
		$value   = ( self::value_to_restore( $event ) ?? array( null ) )[0];
		$current = self::current( $option, $network );
		$shown   = self::ABSENT === $current ? null : $current;
		if ( self::ABSENT !== $current && wp_json_encode( $current ) === wp_json_encode( $value ) ) {
			return array( 'error' => __( 'The setting already has this value.', 'performant-activity-log' ) ) + $none;
		}
		return array(
			'error'   => '',
			'option'  => $option,
			'current' => $shown,
			'value'   => $value,
			'hash'    => self::current_hash( $option, $network ),
		);
	}

	/**
	 * Restore the value an event recorded, if the rules allow and the user saw the current value.
	 *
	 * @param int    $event_id   The event's ID.
	 * @param string $shown_hash current_hash() of the value the confirmation screen showed.
	 * @return array{restored: bool, message: string} The new event's summary, or why nothing changed.
	 */
	public static function restore( int $event_id, string $shown_hash ): array {
		$event = self::event( $event_id );
		if ( null === $event ) {
			return self::refused( __( 'This change is no longer in the log.', 'performant-activity-log' ) );
		}
		$network = self::is_network( $event );
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			return self::refused( __( 'You are not allowed to restore this setting.', 'performant-activity-log' ) );
		}
		$reason = self::can_restore( $event );
		if ( null !== $reason ) {
			return self::refused( $reason );
		}
		$option = (string) $event['object_id'];
		if ( ! hash_equals( self::current_hash( $option, $network ), $shown_hash ) ) {
			return self::refused( __( 'The setting has changed since; review it.', 'performant-activity-log' ) );
		}
		$value   = ( self::value_to_restore( $event ) ?? array( null ) )[0];
		$current = self::current( $option, $network );
		if ( self::ABSENT !== $current && wp_json_encode( $current ) === wp_json_encode( $value ) ) {
			return self::refused( __( 'The setting already has this value.', 'performant-activity-log' ) );
		}
		return self::write( $event_id, $option, $value, $network, self::ABSENT !== $current );
	}

	/**
	 * The hash the confirmation screen sends: SHA-256 of the JSON of the current value, `null` when absent.
	 *
	 * @param string $option  The option name.
	 * @param bool   $network Whether it is a network option.
	 */
	public static function current_hash( string $option, bool $network ): string {
		$current = self::current( $option, $network );
		return hash( 'sha256', (string) wp_json_encode( self::ABSENT === $current ? null : $current ) );
	}

	/**
	 * Write the value; the listener records the event, marked as this restore.
	 *
	 * @param int    $event_id The restored event's ID.
	 * @param string $option   The option name.
	 * @param mixed  $value    The value to put back.
	 * @param bool   $network  Whether it is a network option.
	 * @param bool   $exists   Whether the option exists now.
	 * @return array{restored: bool, message: string}
	 */
	private static function write( int $event_id, string $option, $value, bool $network, bool $exists ): array {
		SettingsListener::restoring( $event_id );
		try {
			if ( $network ) {
				$written = $exists ? update_site_option( $option, $value ) : add_site_option( $option, $value );
			} else {
				$written = $exists ? update_option( $option, $value ) : add_option( $option, $value );
			}
		} catch ( \Throwable ) {
			$written = false;
		} finally {
			SettingsListener::restoring( null );
		}
		if ( ! $written ) {
			return self::refused( __( 'The setting could not be saved.', 'performant-activity-log' ) );
		}
		$summary = SettingsListener::restored();
		return array(
			'restored' => true,
			/* translators: %s: option name. */
			'message'  => $summary ?? sprintf( __( 'Restored setting %s', 'performant-activity-log' ), $option ),
		);
	}

	/**
	 * The value to put back, wrapped in a one-element array (so null is a value), or null when unknown:
	 * an `updated` row's `old`; for a `deleted` row, the `new` of the newest earlier event of the option.
	 *
	 * @param array<string, mixed> $event A row as Store::query() gives it.
	 * @return array{0: mixed}|null
	 */
	private static function value_to_restore( array $event ): ?array {
		$data = is_array( $event['data'] ?? null ) ? $event['data'] : array();
		if ( 'updated' === $event['action'] ) {
			return array_key_exists( 'old', $data ) ? array( $data['old'] ) : null;
		}
		$network = self::is_network( $event );
		$rows    = Store::query(
			array(
				'object_type' => 'option',
				'object_id'   => (string) $event['object_id'],
				'before_id'   => (int) $event['id'],
				'network'     => $network,
				'per_page'    => 100,
			)
		)['rows'];
		usort( $rows, fn( $a, $b ) => $b['id'] <=> $a['id'] );
		foreach ( $rows as $row ) {
			if ( ! empty( $row['data']['network'] ) === $network ) {
				return array_key_exists( 'new', $row['data'] ) ? array( $row['data']['new'] ) : null;
			}
		}
		return null;
	}

	/**
	 * The event with this ID, if this site may restore it: a network option's from any site, else this site's.
	 *
	 * @param int $event_id The event's ID.
	 * @return array<string, mixed>|null
	 */
	private static function event( int $event_id ): ?array {
		$rows  = Store::query(
			array(
				'id'      => $event_id,
				'network' => true,
			)
		)['rows'];
		$event = $rows[0] ?? null;
		if ( null === $event || ( ! self::is_network( $event ) && is_multisite() && get_current_blog_id() !== $event['site_id'] ) ) {
			return null;
		}
		return $event;
	}

	/**
	 * The option's current value, or ABSENT when it does not exist.
	 *
	 * @param string $option  The option name.
	 * @param bool   $network Whether it is a network option.
	 * @return mixed
	 */
	private static function current( string $option, bool $network ) {
		return $network ? get_site_option( $option, self::ABSENT ) : get_option( $option, self::ABSENT );
	}

	/**
	 * Whether the event is about a network option.
	 *
	 * @param array<string, mixed> $event A row.
	 */
	private static function is_network( array $event ): bool {
		return ! empty( $event['data']['network'] );
	}

	/**
	 * Whether a value is `[masked]` or holds it at any depth.
	 *
	 * @param mixed $value A stored value.
	 */
	private static function is_masked( $value ): bool {
		if ( is_array( $value ) ) {
			return array() !== array_filter( $value, array( self::class, 'is_masked' ) );
		}
		return Masker::MASK === $value;
	}

	/**
	 * Whether a value was cut to its hash and size (Listeners\Settings::MAX_BYTES).
	 *
	 * @param mixed $value A stored value.
	 */
	private static function is_cut( $value ): bool {
		return is_array( $value ) && true === ( $value['truncated'] ?? null );
	}

	/**
	 * A refusal.
	 *
	 * @param string $reason Why.
	 * @return array{restored: bool, message: string}
	 */
	private static function refused( string $reason ): array {
		return array(
			'restored' => false,
			'message'  => $reason,
		);
	}
}
