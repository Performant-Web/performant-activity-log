<?php
/**
 * Before/after diffs in the log screen's details row.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

/**
 * Turns an event's stored old/new values into diff markup (F2): each pair in `data.diff` (content,
 * media) and the `old`/`new` pair at the top of `data` (settings). Text is diffed with core's
 * wp_text_diff(), which escapes it; arrays are diffed as pretty JSON. Built from the row already
 * read: no query, except that a deleted user's heir, stored as an ID (#139), is shown by login.
 */
final class LogDiff {

	/**
	 * Split an event's data into the diff markup and the rest, which the details list prints.
	 *
	 * @param array<string, mixed> $row Event.
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	public static function split( array $row ): array {
		$data = is_array( $row['data'] ?? null ) ? $row['data'] : array();
		$html = '';
		if ( isset( $data['diff'] ) && is_array( $data['diff'] ) && self::all_pairs( $data['diff'] ) ) {
			foreach ( $data['diff'] as $field => $pair ) {
				$html .= self::field( self::label( (string) $field, (string) ( $row['type'] ?? '' ) ), $pair );
			}
			unset( $data['diff'] );
		}
		// A secret option's sides are both masked: they stay in the list, so the change still shows.
		if ( self::is_pair( $data ) && $data['old'] !== $data['new'] ) {
			$html .= self::field( (string) ( $row['object_id'] ?? '' ), $data );
			unset( $data['old'], $data['new'] );
		}
		if ( array_key_exists( 'reassigned_to_id', $data ) ) {
			$data = self::heir( $data );
		}
		return array( '' === $html ? '' : '<div class="perflog-diff">' . $html . '</div>', $data );
	}

	/**
	 * A deleted user's heir as their current login, or "a deleted user"; nothing when the content
	 * was deleted too. One lookup, cached by WordPress, and only for this rare event.
	 *
	 * @param array<string, mixed> $data Data with `reassigned_to_id`.
	 * @return array<string, mixed>
	 */
	private static function heir( array $data ): array {
		$id = (int) $data['reassigned_to_id'];
		unset( $data['reassigned_to_id'] );
		if ( $id > 0 ) {
			$user                  = get_userdata( $id );
			$data['reassigned_to'] = $user ? $user->user_login : __( 'a deleted user', 'performant-activity-log' );
		}
		return $data;
	}

	/**
	 * One field's diff, with the note for a cut value; nothing when it did not change.
	 *
	 * @param string               $label The field's name.
	 * @param array<string, mixed> $pair  old and new, maybe with the hashes of cut values.
	 */
	private static function field( string $label, array $pair ): string {
		if ( self::is_oversized( $pair['old'] ) || self::is_oversized( $pair['new'] ) ) {
			return self::oversized( $label, $pair['old'], $pair['new'] );
		}
		$cut   = ! empty( $pair['truncated'] );
		$table = wp_text_diff(
			self::text( $pair['old'] ),
			self::text( $pair['new'] ),
			array(
				'title'       => esc_html( $label ),
				'title_left'  => esc_html__( 'Before', 'performant-activity-log' ),
				'title_right' => esc_html__( 'After', 'performant-activity-log' ),
			)
		);
		if ( '' === $table && ! $cut ) {
			return '';
		}
		$html = '' === $table ? self::title( $label ) : $table;
		if ( $cut ) {
			$html .= sprintf(
				'<p class="perflog-diff-note">%s</p>%s',
				esc_html__( 'Only the first 64 KB is stored; the full values differ (SHA-256 shown).', 'performant-activity-log' ),
				self::sides( (string) ( $pair['old_sha256'] ?? '' ), (string) ( $pair['new_sha256'] ?? '' ) )
			);
		}
		return '<div class="perflog-diff-field">' . $html . '</div>';
	}

	/**
	 * A settings change with a side too large to store: each side's size, or its value.
	 *
	 * @param string $label The field's name.
	 * @param mixed  $before The value before, or its hash and size.
	 * @param mixed  $after  The value after, or its hash and size.
	 */
	private static function oversized( string $label, $before, $after ): string {
		$side = static function ( $value ): string {
			if ( ! self::is_oversized( $value ) ) {
				return '<pre>' . esc_html( self::text( $value ) ) . '</pre>';
			}
			/* translators: %s: size in bytes. */
			return esc_html( sprintf( __( 'Too large to store (%s bytes)', 'performant-activity-log' ), number_format_i18n( (int) $value['bytes'] ) ) );
		};
		return '<div class="perflog-diff-field">' . self::title( $label ) . self::sides( $side( $before ), $side( $after ), false ) . '</div>';
	}

	/**
	 * A field's name, where there is no diff table to caption.
	 *
	 * @param string $label The field's name.
	 */
	private static function title( string $label ): string {
		return '<p class="perflog-diff-title">' . esc_html( $label ) . '</p>';
	}

	/**
	 * Before and after as a list.
	 *
	 * @param string $before The value before.
	 * @param string $after  The value after.
	 * @param bool   $escape Whether the values are plain text (false: already markup).
	 */
	private static function sides( string $before, string $after, bool $escape = true ): string {
		return sprintf(
			'<dl class="perflog-data"><dt>%s</dt><dd>%s</dd><dt>%s</dt><dd>%s</dd></dl>',
			esc_html__( 'Before', 'performant-activity-log' ),
			$escape ? esc_html( $before ) : $before,
			esc_html__( 'After', 'performant-activity-log' ),
			$escape ? esc_html( $after ) : $after
		);
	}

	/**
	 * A value as diffable text: scalars as they are, anything else as pretty JSON.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Whether a value has both an old and a new side.
	 *
	 * @param mixed $value Value.
	 * @phpstan-assert-if-true array<string, mixed> $value
	 */
	private static function is_pair( $value ): bool {
		return is_array( $value ) && array_key_exists( 'old', $value ) && array_key_exists( 'new', $value );
	}

	/**
	 * Whether every field of a `diff` is an old/new pair.
	 *
	 * @param array<mixed> $diff The diff.
	 */
	private static function all_pairs( array $diff ): bool {
		return array() !== $diff && array() === array_filter( $diff, static fn( $pair ) => ! self::is_pair( $pair ) );
	}

	/**
	 * Whether a settings side was too large to store and is its hash and size (Listeners\Settings).
	 *
	 * @param mixed $value Value.
	 * @phpstan-assert-if-true array{sha256: string, bytes: int, truncated: true} $value
	 */
	private static function is_oversized( $value ): bool {
		return is_array( $value ) && array( 'bytes', 'sha256', 'truncated' ) === self::sorted_keys( $value ) && true === $value['truncated'];
	}

	/**
	 * An array's keys, sorted.
	 *
	 * @param array<mixed> $value Array.
	 * @return array<int|string>
	 */
	private static function sorted_keys( array $value ): array {
		$keys = array_keys( $value );
		sort( $keys );
		return $keys;
	}

	/**
	 * A field's name for people: the post fields content and media keep, else the key as stored.
	 *
	 * @param string $field The stored key.
	 * @param string $type  The event type.
	 */
	private static function label( string $field, string $type ): string {
		$media  = 'media' === $type;
		$labels = array(
			'post_title'   => __( 'Title', 'performant-activity-log' ),
			'post_content' => $media ? __( 'Description', 'performant-activity-log' ) : __( 'Content', 'performant-activity-log' ),
			'post_excerpt' => $media ? __( 'Caption', 'performant-activity-log' ) : __( 'Excerpt', 'performant-activity-log' ),
			'post_status'  => __( 'Status', 'performant-activity-log' ),
			'post_name'    => __( 'Slug', 'performant-activity-log' ),
			'alt'          => __( 'Alternative text', 'performant-activity-log' ),
		);
		return $labels[ $field ] ?? $field;
	}
}
