<?php
/**
 * The Role filter: the users who hold a role now.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

/**
 * Turns a role into user IDs for Store::query()'s `user_ids` argument. It holds no admin-only
 * code, so the CLI and the REST API can use it too.
 */
final class RoleFilter {

	/**
	 * The most users one lookup returns.
	 */
	private const LIMIT = 1000;

	/**
	 * IDs of the first 1,000 users (by ID) of this site who hold the role: one query.
	 *
	 * @param string $role Role slug.
	 * @return int[]|null Null for a role that does not exist: no role filter.
	 */
	public static function user_ids( string $role ): ?array {
		if ( ! isset( wp_roles()->roles[ $role ] ) ) {
			return null;
		}
		$ids = get_users(
			array(
				'role'        => $role,
				'fields'      => 'ID',
				'number'      => self::LIMIT,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
				'blog_id'     => get_current_blog_id(),
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Whether the lookup hit the cap, so more users may hold the role.
	 *
	 * @param int[] $ids The IDs from user_ids().
	 */
	public static function truncated( array $ids ): bool {
		return count( $ids ) >= self::LIMIT;
	}
}
