<?php
/**
 * Listeners\Network: multisite network actions (F1; issue #28).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Listeners\Network;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Network.
 */
class NetworkListenerTest extends RecorderTestCase {

	/**
	 * The super admin who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			return;
		}
		$this->without_setting_events();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->admin );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
		$this->forget_removals();
	}

	public function tear_down() {
		if ( is_multisite() ) {
			$this->forget_removals();
		}
		parent::tear_down();
	}

	public function test_the_listener_is_hooked_on_multisite_only() {
		$hooked = false;
		foreach ( $GLOBALS['wp_filter']['granted_super_admin']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$hooked = $hooked || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Network );
			}
		}
		$this->assertSame( is_multisite(), $hooked );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_creating_a_site_is_one_event_with_its_address() {
		$this->multisite_only();
		$site = self::factory()->blog->create_and_get( array( 'path' => '/three/' ) );
		$rows = $this->network_rows();

		$this->assertCount( 1, $rows, 'Adding the first administrator is part of created.' );
		$this->assertSame( array( 'created', 'Created site ' . $site->domain . '/three/', 'site', (string) $site->blog_id, $this->admin, 1 ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'url' => $site->domain . '/three/' ), $rows[0]['data'] );
	}

	/**
	 * Multisite only (issue #66): a deleted site's events stay in the network table, age out like
	 * any other row, and show on no other site's log. Only the `deleted` event is added.
	 *
	 * @group ms-required
	 */
	public function test_a_deleted_sites_events_stay_in_the_network_table() {
		$this->multisite_only();
		$site = $this->site();
		switch_to_blog( $site->blog_id );
		$this->record_one( $this->recordable( 'Updated a post on the site about to be deleted' ) );
		restore_current_blog();
		$before = Store::query( array( 'network' => true ) )['total'];

		$this->assertTrue( (bool) wp_delete_site( $site->blog_id ) );
		$rows = $this->network_rows();
		$all  = Store::query( array( 'network' => true ) );
		global $wpdb;

		$this->assertSame( '', $wpdb->last_error, 'Deleting the site raises no database error.' );
		$this->assertSame( $before + 1, $all['total'], 'Only the deleted event is added; nothing is removed.' );
		$this->assertContains( (int) $site->blog_id, array_column( $all['rows'], 'site_id' ), 'The deleted site\'s row is still there.' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'deleted', 'Deleted site ' . $site->domain . $site->path, 'site', (string) $site->blog_id, $this->admin, 1 ), $this->shape( $rows[0] ) );
		$this->assertSame( array(), array_filter( Store::query()['rows'], static fn( $row ) => (int) $site->blog_id === (int) $row['site_id'] ), 'The main site\'s log does not show the deleted site\'s events.' );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_status_changes_are_one_event_each() {
		$this->multisite_only();
		$site = $this->site();
		$url  = $site->domain . $site->path;
		foreach ( array( 'archived', 'spam', 'deleted' ) as $status ) {
			update_blog_status( $site->blog_id, $status, '1' );
			update_blog_status( $site->blog_id, $status, '0' );
		}
		$rows = array_reverse( $this->network_rows() );

		$this->assertSame(
			array(
				array( 'archived', "Archived site {$url}" ),
				array( 'unarchived', "Unarchived site {$url}" ),
				array( 'spammed', "Marked site {$url} as spam" ),
				array( 'unspammed', "Marked site {$url} as not spam" ),
				array( 'deactivated', "Deactivated site {$url}" ),
				array( 'activated', "Activated site {$url}" ),
			),
			array_map(
				static fn( $row ) => array( $row['action'], $row['summary'] ),
				$rows
			)
		);
		foreach ( $rows as $row ) {
			$this->assertSame( array( 'site', (string) $site->blog_id, 1 ), array( $row['object_type'], $row['object_id'], $row['site_id'] ) );
		}
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_deleting_a_site_from_the_network_admin_is_logged_on_the_main_site() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$site = $this->site();
		wpmu_delete_blog( $site->blog_id, true );
		$rows = $this->network_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'deleted', 'Deleted site ' . $site->domain . $site->path, 'site', (string) $site->blog_id, $this->admin, 1 ), $this->shape( $rows[0] ) );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_adding_and_removing_a_user_from_the_network_admin_is_logged_on_the_main_site() {
		$this->multisite_only();
		$site = $this->site();
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'carol' ) );
		$url  = $site->domain . $site->path;
		$this->forget_buffer();
		add_user_to_blog( $site->blog_id, $user->ID, 'editor' );
		remove_user_from_blog( $user->ID, $site->blog_id );
		$rows = $this->network_rows();

		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'added_to_site', "Added carol to site {$url} as Editor", 'user', (string) $user->ID, $this->admin, 1 ), $this->shape( $rows[1] ) );
		$this->assertSame(
			array(
				'site_id' => (int) $site->blog_id,
				'role'    => 'editor',
			),
			$rows[1]['data']
		);
		$this->assertSame( array( 'removed_from_site', "Removed carol from site {$url}", 'user', (string) $user->ID, $this->admin, 1 ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'site_id' => (int) $site->blog_id ), $rows[0]['data'] );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_a_user_added_from_a_sites_own_admin_is_logged_on_that_site() {
		$this->multisite_only();
		$site = $this->site();
		$user = self::factory()->user->create();
		$this->forget_buffer();
		switch_to_blog( $site->blog_id );
		add_user_to_blog( $site->blog_id, $user, 'author' );
		$rows = $this->network_rows();
		restore_current_blog();

		$this->assertCount( 1, $rows );
		$this->assertSame( (int) $site->blog_id, $rows[0]['site_id'] );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_deleting_a_user_from_the_network_records_no_removal() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		$site = $this->site();
		add_user_to_blog( $site->blog_id, $user, 'author' );
		$this->forget_buffer();
		wpmu_delete_user( $user );

		$this->assertSame( array(), $this->network_rows() );
		switch_to_blog( $site->blog_id );
		$there = $this->network_rows();
		restore_current_blog();
		$this->assertSame( array(), $there );
	}

	/**
	 * Multisite only (issue #58): "Delete" in a site's Users screen only removes the user from it.
	 *
	 * @group ms-required
	 */
	public function test_deleting_a_user_in_a_sites_admin_is_one_removal() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$site = $this->site();
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'carol' ) );
		add_user_to_blog( $site->blog_id, $user->ID, 'editor' );
		$this->forget_buffer();
		switch_to_blog( $site->blog_id );
		wp_delete_user( $user->ID );
		$this->shutdown();
		$rows = $this->flushed_rows();
		restore_current_blog();

		$this->assertCount( 1, $rows, 'No user deleted: the user still exists on the network.' );
		$this->assertSame( array( 'removed_from_site', 'Removed carol from site ' . $site->domain . $site->path, 'user', (string) $user->ID, $this->admin, (int) $site->blog_id ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'site_id' => (int) $site->blog_id ), $rows[0]['data'] );
	}

	/**
	 * Multisite only (issue #86): Network Admin → Users → Delete removes the user from each of
	 * their sites before it calls wpmu_delete_user().
	 *
	 * @group ms-required
	 */
	public function test_a_network_admin_deletion_removing_the_user_from_each_site_first_is_one_deleted() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$user  = self::factory()->user->create_and_get( array( 'user_login' => 'carol' ) );
		$sites = array( $this->site(), $this->site(), $this->site() );
		foreach ( $sites as $site ) {
			add_user_to_blog( $site->blog_id, $user->ID, 'author' );
		}
		$this->forget_buffer();
		foreach ( $sites as $site ) {
			remove_user_from_blog( $user->ID, $site->blog_id );
		}
		wpmu_delete_user( $user->ID );
		$this->shutdown();
		$rows = $this->user_rows();

		$this->assertSame( array( array( 'user', 'deleted', (string) $user->ID ) ), array_map( array( $this, 'what' ), $rows ) );
		foreach ( $sites as $site ) {
			switch_to_blog( $site->blog_id );
			$there = $this->user_rows();
			restore_current_blog();
			$this->assertSame( array(), $there );
		}
	}

	/**
	 * Multisite only (issue #86): a removal on its own is recorded at shutdown, as before.
	 *
	 * @group ms-required
	 */
	public function test_a_removal_alone_is_recorded_at_shutdown_on_the_callers_site() {
		$this->multisite_only();
		$site = $this->site();
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'carol' ) );
		add_user_to_blog( $site->blog_id, $user->ID, 'editor' );
		$this->forget_buffer();
		remove_user_from_blog( $user->ID, $site->blog_id );
		$this->shutdown();
		$rows = $this->user_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'removed_from_site', 'Removed carol from site ' . $site->domain . $site->path, 'user', (string) $user->ID, $this->admin, 1 ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'site_id' => (int) $site->blog_id ), $rows[0]['data'] );
	}

	/**
	 * Multisite only (issue #86): deleting one user keeps another user's removal.
	 *
	 * @group ms-required
	 */
	public function test_a_removal_and_another_users_deletion_in_one_request() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$site  = $this->site();
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();
		add_user_to_blog( $site->blog_id, $alice, 'author' );
		add_user_to_blog( $site->blog_id, $bob, 'author' );
		$this->forget_buffer();
		remove_user_from_blog( $alice, $site->blog_id );
		remove_user_from_blog( $bob, $site->blog_id );
		wpmu_delete_user( $bob );
		$this->shutdown();
		$what = array_map( array( $this, 'what' ), $this->user_rows() );
		sort( $what );

		$this->assertSame( array( array( 'network', 'removed_from_site', (string) $alice ), array( 'user', 'deleted', (string) $bob ) ), $what );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_granting_and_revoking_super_admin() {
		$this->multisite_only();
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'carol' ) );
		$this->forget_buffer();
		grant_super_admin( $user->ID );
		revoke_super_admin( $user->ID );
		$rows = $this->network_rows();

		$this->assertSame( array( 'super_admin_revoked', 'Revoked super admin from carol', 'user', (string) $user->ID, $this->admin, 1 ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'super_admin_granted', 'Granted super admin to carol', 'user', (string) $user->ID, $this->admin, 1 ), $this->shape( $rows[1] ) );
		$this->assertCount( 2, $rows );
	}

	/**
	 * Skip on a single site.
	 */
	private function multisite_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * A new site, with the buffer emptied after.
	 *
	 * @return \WP_Site
	 */
	private function site(): \WP_Site {
		$site = self::factory()->blog->create_and_get();
		$this->forget_buffer();
		return $site;
	}

	/**
	 * Run the request's shutdown, as WordPress does at its end, then write the buffer and read
	 * back the current site's `network` rows, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function network_rows(): array {
		$this->shutdown();
		return array_values( array_filter( $this->flushed_rows(), static fn( $row ) => 'network' === $row['type'] ) );
	}

	/**
	 * The current site's `network` and `user` rows, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function user_rows(): array {
		return array_values( array_filter( $this->flushed_rows(), static fn( $row ) => in_array( $row['type'], array( 'network', 'user' ), true ) ) );
	}

	/**
	 * Fire shutdown. Core's output-buffer flush is unhooked, as it would close PHPUnit's buffer;
	 * WP_UnitTestCase restores the hooks after the test.
	 */
	private function shutdown(): void {
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
	}

	/**
	 * Forget the removals the listener holds for shutdown, as a new request would.
	 */
	private function forget_removals(): void {
		foreach ( $GLOBALS['wp_filter']['remove_user_from_blog']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Network ) {
					$property = perflog_accessible( new \ReflectionProperty( Network::class, 'removals' ) );
					if ( PHP_VERSION_ID < 80100 ) {
						// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
						$property->setAccessible( true );
					}
					$property->setValue( $callback['function'][0], array() );
				}
			}
		}
	}

	/**
	 * A row's type, action and object.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function what( array $row ): array {
		return array( $row['type'], $row['action'], $row['object_id'] );
	}

	/**
	 * The fields the issue lists, plus who and where.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'], $row['site_id'] );
	}
}
