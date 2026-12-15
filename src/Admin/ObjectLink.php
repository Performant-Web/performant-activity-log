<?php
/**
 * The address of an event's object on its own WordPress screen.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

/**
 * Builds the link from the row's stored `object_type` and `object_id` only: no object is loaded
 * and no capability is checked, so a page of rows costs no query (SPEC §7, §8). The linked
 * screen applies WordPress's own checks, and says so when the item no longer exists.
 */
final class ObjectLink {

	/**
	 * Object types edited at `post.php`.
	 */
	private const POSTS = array( 'post', 'attachment', 'product' );

	/**
	 * The object's admin screen, or '' when it has none: an option, an unknown or empty type, or
	 * a row that records the object's deletion.
	 *
	 * @param array<string, mixed> $row Event, with `action`, `object_type` and `object_id`.
	 */
	public static function url( array $row ): string {
		if ( 'deleted' === (string) ( $row['action'] ?? '' ) ) {
			return '';
		}
		$type = (string) ( $row['object_type'] ?? '' );
		$id   = (string) ( $row['object_id'] ?? '' );
		if ( in_array( $type, self::POSTS, true ) ) {
			return self::by_id( 'post.php?post=%d&action=edit', $id );
		}
		switch ( $type ) {
			case 'comment':
				return self::by_id( 'comment.php?action=editcomment&c=%d', $id );
			case 'user':
				return self::by_id( 'user-edit.php?user_id=%d', $id );
			case 'plugin':
				return admin_url( 'plugins.php' );
			case 'theme':
				return '' === $id ? admin_url( 'themes.php' ) : admin_url( 'themes.php?theme=' . rawurlencode( $id ) );
			case 'core':
				return admin_url( 'update-core.php' );
			case 'site':
				return (int) $id > 0 ? network_admin_url( 'site-info.php?id=' . (int) $id ) : '';
		}
		return '';
	}

	/**
	 * An admin URL holding a positive numeric ID, or '' without one.
	 *
	 * @param string $path The path, with %d for the ID.
	 * @param string $id   The stored ID.
	 */
	private static function by_id( string $path, string $id ): string {
		return (int) $id > 0 ? admin_url( sprintf( $path, (int) $id ) ) : '';
	}
}
