<?php
/**
 * Admin\ObjectLink: each event's link to its object's own WordPress screen (issue #54).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\ObjectLink;
use WP_UnitTestCase;

/**
 * Pure apart from admin_url() and network_admin_url().
 */
class ObjectLinkTest extends WP_UnitTestCase {

	/**
	 * The URL for a row with this object.
	 *
	 * @param string $type   Object type.
	 * @param string $id     Object ID.
	 * @param string $action Action.
	 */
	private static function url( string $type, string $id, string $action = 'updated' ): string {
		return ObjectLink::url(
			array(
				'action'      => $action,
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
	}

	public function test_each_object_type_links_to_its_screen(): void {
		$this->assertSame( admin_url( 'post.php?post=12&action=edit' ), self::url( 'post', '12' ) );
		$this->assertSame( admin_url( 'post.php?post=13&action=edit' ), self::url( 'attachment', '13' ) );
		$this->assertSame( admin_url( 'post.php?post=14&action=edit' ), self::url( 'product', '14' ) );
		$this->assertSame( admin_url( 'comment.php?action=editcomment&c=5' ), self::url( 'comment', '5' ) );
		$this->assertSame( admin_url( 'user-edit.php?user_id=3' ), self::url( 'user', '3' ) );
		$this->assertSame( admin_url( 'plugins.php' ), self::url( 'plugin', 'akismet/akismet.php', 'activated' ) );
		$this->assertSame( admin_url( 'themes.php?theme=twentytwentyfive' ), self::url( 'theme', 'twentytwentyfive', 'activated' ) );
		$this->assertSame( admin_url( 'update-core.php' ), self::url( 'core', 'wordpress' ) ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- an ID, not text.
		$this->assertSame( network_admin_url( 'site-info.php?id=2' ), self::url( 'site', '2', 'created' ) );
	}

	public function test_no_link_for_an_option_an_unknown_or_empty_type_or_a_deletion(): void {
		$this->assertSame( '', self::url( 'option', 'blogname' ) );
		$this->assertSame( '', self::url( 'shop_order', '9' ) );
		$this->assertSame( '', self::url( 'something', '9' ) );
		$this->assertSame( '', self::url( '', '' ) );
		$this->assertSame( '', self::url( 'post', '12', 'deleted' ) );
		$this->assertSame( '', self::url( 'theme', 'twentytwentyfive', 'deleted' ) );
		$this->assertSame( '', ObjectLink::url( array() ) );
	}

	public function test_numeric_ids_are_integers_and_a_theme_folder_is_encoded(): void {
		$this->assertSame( '', self::url( 'post', 'abc' ), 'No ID, no link.' );
		$this->assertSame( admin_url( 'post.php?post=12&action=edit' ), self::url( 'post', '12"><script>' ) );
		$this->assertSame( admin_url( 'themes.php?theme=my%20theme' ), self::url( 'theme', 'my theme' ) );
		$this->assertStringNotContainsString( '&x=', self::url( 'theme', 'a&x=1' ) );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_a_site_links_to_the_network_admin_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$url = self::url( 'site', '2', 'created' );

		$this->assertStringStartsWith( network_admin_url(), $url );
		$this->assertStringContainsString( '/wp-admin/network/site-info.php?id=2', $url );
	}
}
