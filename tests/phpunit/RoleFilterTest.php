<?php
/**
 * RoleFilter: the role lookup for the Role filter.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\RoleFilter;
use WP_UnitTestCase;

/**
 * Covers RoleFilter.
 */
class RoleFilterTest extends WP_UnitTestCase {

	public function test_ids_of_the_role() {
		$a = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$b = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::factory()->user->create( array( 'role' => 'editor' ) );
		$ids = RoleFilter::user_ids( 'administrator' );
		$this->assertContains( $a, $ids );
		$this->assertContains( $b, $ids );
		$this->assertSame( array_values( array_unique( $ids ) ), $ids );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
		$this->assertFalse( RoleFilter::truncated( $ids ) );
	}

	public function test_unknown_role_is_null() {
		$this->assertNull( RoleFilter::user_ids( 'no_such_role' ) );
	}

	public function test_cap_of_1000_ascending() {
		$first = 0;
		for ( $i = 0; $i < 1001; $i++ ) {
			$id    = self::factory()->user->create( array( 'role' => 'contributor' ) );
			$first = $first ? $first : $id;
		}
		$ids = RoleFilter::user_ids( 'contributor' );
		$this->assertCount( 1000, $ids );
		$this->assertSame( $first, $ids[0] );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
		$this->assertTrue( RoleFilter::truncated( $ids ) );
	}

	public function test_one_query() {
		global $wpdb;
		self::factory()->user->create( array( 'role' => 'author' ) );
		wp_roles();
		$before = $wpdb->num_queries;
		RoleFilter::user_ids( 'author' );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	/**
	 * Only this site's users count on multisite.
	 *
	 * @group ms-required
	 */
	public function test_only_users_of_this_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other = self::factory()->blog->create();
		$here  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$there = self::factory()->user->create( array( 'role' => '' ) );
		add_user_to_blog( $other, $there, 'editor' );
		$ids = RoleFilter::user_ids( 'editor' );
		$this->assertContains( $here, $ids );
		$this->assertNotContains( $there, $ids );
	}
}
