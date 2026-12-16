<?php
/**
 * Listeners\Users: users created, given a role, deleted, and edited (F1; issue #6).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Users.
 */
class UsersListenerTest extends RecorderTestCase {

	/**
	 * The administrator who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	public function test_creating_a_user_is_one_event_with_the_role() {
		$id   = wp_insert_user(
			array(
				'user_login' => 'carol',
				'user_pass'  => 'a long secret',
				'role'       => 'editor',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows, 'No role_changed while the user is created.' );
		$this->assertSame( array( 'user', 'created', 'Created user carol', 'user', (string) $id, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'role' => 'editor' ), $rows[0]['data'] );
	}

	public function test_a_role_change_stores_both_roles() {
		$user = $this->carol();
		$user->set_role( 'author' );
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'user', 'role_changed', 'Changed carol’s role from Editor to Author', 'user', (string) $user->ID, $this->admin ), $this->shape( $row ) );
		$this->assertSame( array( 'role' => array( 'editor', 'author' ) ), $row['data'] );
	}

	public function test_deleting_a_user_stores_who_got_the_content_by_id() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site: on multisite wp_delete_user() only removes the user from the site.' );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$user = $this->carol();
		$heir = self::factory()->user->create( array( 'user_login' => 'heir_dave' ) );
		$this->forget_buffer();
		wp_delete_user( $user->ID, $heir );
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'user', 'deleted', 'Deleted user carol', 'user', (string) $user->ID, $this->admin ), $this->shape( $row ) );
		$this->assertSame( array( 'reassigned_to_id' => $heir ), $row['data'] );
		$this->assertStringNotContainsString( 'heir_dave', (string) wp_json_encode( $row ), 'The heir is stored as an ID only (#139).' );
	}

	public function test_deleting_a_user_with_their_content_stores_no_heir() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site: on multisite wp_delete_user() only removes the user from the site.' );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->carol()->ID );

		$this->assertSame( array( 'reassigned_to_id' => 0 ), $this->flushed_rows()[0]['data'] );
	}

	public function test_a_profile_update_names_the_changed_fields_and_keeps_only_the_display_names() {
		$user = $this->carol();
		wp_update_user(
			array(
				'ID'           => $user->ID,
				'display_name' => 'Carol D.',
				'first_name'   => 'Carol',
				'last_name'    => 'Danvers',
				'nickname'     => 'cd',
				'user_url'     => 'https://example.org',
				'user_email'   => 'carol.new@example.com',
			)
		);
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'user', 'profile_updated', 'Updated carol’s profile', 'user', (string) $user->ID, $this->admin ), $this->shape( $row ) );
		$this->assertSame(
			array(
				'fields'       => array( 'display_name', 'first_name', 'last_name', 'nickname', 'website', 'email' ),
				'display_name' => array( 'carol', 'Carol D.' ),
			),
			$row['data']
		);
		$this->assertNoTrace( array( 'carol@example.com', 'carol.new@example.com', 'Danvers', 'example.org' ) );
	}

	public function test_a_password_change_is_its_own_event_with_no_value_of_any_kind() {
		$user = $this->carol();
		$old  = $user->user_pass;
		wp_update_user(
			array(
				'ID'        => $user->ID,
				'user_pass' => 'brand new secret',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'user', 'password_changed', 'Changed carol’s password', 'user', (string) $user->ID, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array(), $rows[0]['data'] );
		$this->assertNoTrace( array( 'brand new secret', $old, get_userdata( $user->ID )->user_pass, '$wp$', '$P$' ) );
	}

	/**
	 * Multisite only (issue #58).
	 *
	 * @group ms-required
	 */
	public function test_deleting_a_user_from_the_network_is_one_deleted_event_on_the_callers_site() {
		$this->multisite_only();
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$user = $this->carol();
		$site = self::factory()->blog->create();
		add_user_to_blog( $site, $user->ID, 'author' );
		$this->forget_buffer();
		wpmu_delete_user( $user->ID );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows, 'No removed_from_site for the sites the user is removed from.' );
		$this->assertSame( array( 'user', 'deleted', 'Deleted user carol', 'user', (string) $user->ID, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'network' => true ), $rows[0]['data'] );
		$this->assertSame( 1, $rows[0]['site_id'] );
	}

	/**
	 * Multisite only (issue #58).
	 *
	 * @group ms-required
	 */
	public function test_adding_a_user_to_a_site_is_no_role_change_but_a_later_change_is() {
		$this->multisite_only();
		$user = $this->carol();
		$site = self::factory()->blog->create();
		$this->forget_buffer();
		switch_to_blog( $site );
		add_user_to_blog( $site, $user->ID, 'editor' );
		$added = $this->user_rows();
		( new \WP_User( $user->ID ) )->set_role( 'author' );
		$changed = $this->user_rows();
		restore_current_blog();

		$this->assertSame( array(), $added, 'network added_to_site holds the role.' );
		$this->assertCount( 1, $changed );
		$this->assertSame( array( 'user', 'role_changed', 'Changed carol’s role from Editor to Author', 'user', (string) $user->ID, $this->admin ), $this->shape( $changed[0] ) );
	}

	/**
	 * Multisite only (issue #58).
	 *
	 * @group ms-required
	 */
	public function test_a_new_sites_first_administrator_records_no_role_change() {
		$this->multisite_only();
		$user = $this->carol();
		$site = wpmu_create_blog( (string) get_network()->domain, '/four/', 'Four', $user->ID );
		$this->assertIsInt( $site );
		$here = $this->user_rows();
		switch_to_blog( $site );
		$there = $this->user_rows();
		restore_current_blog();

		$this->assertSame( array(), array_merge( $here, $there ), 'network created holds the first administrator.' );
	}

	/**
	 * An editor called carol, with the buffer emptied after.
	 *
	 * @return \WP_User
	 */
	private function carol(): \WP_User {
		$user = self::factory()->user->create_and_get(
			array(
				'user_login'   => 'carol',
				'user_email'   => 'carol@example.com',
				'display_name' => 'carol',
				'role'         => 'editor',
			)
		);
		$this->forget_buffer();
		return $user;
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
	 * Write the buffer and read back the current site's `user` rows, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function user_rows(): array {
		return array_values( array_filter( $this->flushed_rows(), static fn( $row ) => 'user' === $row['type'] ) );
	}

	/**
	 * The fields the issue lists, plus who.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'] );
	}

	/**
	 * None of the strings appears anywhere in the table.
	 *
	 * @param string[] $needles Strings.
	 */
	private function assertNoTrace( array $needles ): void {
		global $wpdb;
		$table = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', Store::table() ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $needles as $needle ) {
			$this->assertStringNotContainsString( $needle, stripslashes( $table ) );
		}
	}
}
