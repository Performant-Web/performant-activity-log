<?php
/**
 * The personal-data eraser (#35): a user's rows anonymised in Tools → Erase Personal Data.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\PrivacyEraser;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers PrivacyEraser and Store::user_rows() / Store::update_rows().
 */
class PrivacyEraserTest extends StoreTestCase {

	/**
	 * The eraser under test.
	 *
	 * @var PrivacyEraser
	 */
	private PrivacyEraser $eraser;

	/**
	 * A fresh login per test: dropping the table commits, so an earlier test's user can remain.
	 *
	 * @var string
	 */
	private string $login;

	/**
	 * Tests run so far in this process: numbers each test's login, so no two collide.
	 *
	 * @var int
	 */
	private static int $count = 0;

	public function set_up() {
		parent::set_up();
		$this->eraser = new PrivacyEraser();
		$this->login  = 'erasable' . ( ++self::$count );
	}

	public function test_the_eraser_is_listed_by_wordpress(): void {
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, applied as the erase tool does.
		$this->assertArrayHasKey( PrivacyEraser::ID, $erasers );
		$this->assertSame( 'Activity log', $erasers[ PrivacyEraser::ID ]['eraser_friendly_name'] );
		$this->assertIsCallable( $erasers[ PrivacyEraser::ID ]['callback'] );
	}

	public function test_none_of_the_users_ip_browser_or_names_remain_and_the_rows_do(): void {
		$user = $this->user();
		Store::insert_many(
			array(
				$this->mine( $user ),
				$this->mine(
					$user,
					array(
						'type'        => 'user',
						'action'      => 'profile_updated',
						'object_type' => 'user',
						'object_id'   => (string) $user,
						'summary'     => 'Updated ' . $this->login . '’s profile',
						'data'        => array(
							'fields'       => array( 'display_name' ),
							'display_name' => array( 'Old Erasable Name', 'Erasable Person' ),
						),
					)
				),
				$this->mine(
					$user,
					array(
						'type'        => 'auth',
						'action'      => 'login_failed',
						'object_type' => 'user',
						'object_id'   => (string) $user,
						'summary'     => 'Failed login for ' . $this->login,
					)
				),
			)
		);

		$result = $this->eraser->erase( $this->email(), 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( array( 'Activity log entries were kept for the site\'s records, with the IP address, browser and name removed.' ), $result['messages'] );

		$rows = $this->all_rows();
		$this->assertCount( 3, $rows, 'The rows themselves remain.' );
		$dump = (string) wp_json_encode( $rows, JSON_UNESCAPED_UNICODE );
		foreach ( array( '198.51.100.7', 'Chrome on Windows', 'Erasable Person', 'Old Erasable Name', $this->login ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $dump );
		}
		foreach ( $rows as $row ) {
			$this->assertSame( (string) $user, $row['user_id'], 'user_id is kept.' );
			$this->assertSame( 'Erased user', $row['user_label'] );
		}
		$this->assertStringContainsString( '[erased]', $dump );
		$this->assertStringContainsString( 'Updated an erased user’s profile', $dump );
	}

	public function test_a_row_about_the_user_by_another_admin_names_an_erased_user_and_keeps_the_rest(): void {
		$user  = $this->user();
		$admin = $this->event(
			array(
				'user_id'     => 1,
				'user_label'  => 'Site Admin',
				'type'        => 'user',
				'action'      => 'role_changed',
				'object_type' => 'user',
				'object_id'   => (string) $user,
				'summary'     => 'Changed ' . $this->login . '’s role from Subscriber to Editor',
				'data'        => array( 'role' => array( 'subscriber', 'editor' ) ),
			)
		);
		Store::insert_many( array( $admin ) );

		$this->eraser->erase( $this->email(), 1 );

		$row = $this->all_rows()[0];
		$this->assertSame( 'Changed an erased user’s role from Subscriber to Editor', $row['summary'] );
		$this->assertSame( 'Site Admin', $row['user_label'] );
		$this->assertSame( '203.0.113.0', $row['ip'] );
		$this->assertSame( 'Firefox on Linux', $row['ua_short'] );
	}

	public function test_1200_rows_erase_in_three_bounded_calls(): void {
		$user   = $this->user();
		$events = array();
		for ( $i = 0; $i < 1200; $i++ ) {
			$events[] = $this->mine( $user );
		}
		foreach ( array_chunk( $events, 400 ) as $chunk ) {
			Store::insert_many( $chunk );
		}

		$updates = array();
		$spy     = static function ( $sql ) use ( &$updates ) {
			if ( str_starts_with( ltrim( (string) $sql ), 'UPDATE' ) && str_contains( (string) $sql, Store::table() ) ) {
				$updates[] = (string) $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$results = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$results[] = $this->eraser->erase( $this->email(), $page );
		}
		remove_filter( 'query', $spy );

		$this->assertSame( array( false, false, true ), array_column( $results, 'done' ) );
		$this->assertSame( array( true, true, true ), array_column( $results, 'items_removed' ) );
		$this->assertNotEmpty( $updates );
		foreach ( $updates as $sql ) {
			$this->assertSame( 1, preg_match( '/WHERE id IN \(([\d, ]+)\)\s*$/', $sql, $ids ), 'Every UPDATE is bound to a list of IDs.' );
			$this->assertLessThanOrEqual( 500, count( explode( ',', $ids[1] ) ) );
		}

		global $wpdb;
		$left = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ip <> '' OR ua_short <> '' OR user_label <> 'Erased user'", Store::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $left );
	}

	public function test_another_users_rows_are_untouched(): void {
		$user  = $this->user();
		$other = $this->event(
			array(
				'user_id'    => 1,
				'user_label' => 'Someone Else',
			)
		);
		Store::insert_many( array( $this->mine( $user ), $other ) );
		$before = $this->all_rows()[1];

		$this->eraser->erase( $this->email(), 1 );

		$this->assertSame( $before, $this->all_rows()[1] );
	}

	public function test_an_unknown_email_changes_nothing(): void {
		Store::insert_many( array( $this->event() ) );
		$before = $this->all_rows();

		$result = $this->eraser->erase( 'nobody-' . $this->login . '@example.com', 1 );

		$this->assertFalse( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( $before, $this->all_rows() );
	}

	public function test_with_the_table_missing_it_is_done_without_an_error(): void {
		$this->user();
		$this->drop_table();
		global $wpdb;
		$wpdb->last_error = '';

		$result = $this->eraser->erase( $this->email(), 1 );

		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertFalse( Store::exists(), 'Nothing created the table again.' );
	}

	public function test_a_second_run_removes_nothing_more(): void {
		$user = $this->user();
		Store::insert_many( array( $this->mine( $user ) ) );
		$this->eraser->erase( $this->email(), 1 );

		$again = $this->eraser->erase( $this->email(), 1 );

		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_rows_on_every_site_are_erased(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user  = $this->user();
		$other = self::factory()->blog->create();
		$main  = $this->mine( $user );
		$sub   = $this->mine( $user );

		$main['site_id'] = 1;
		$sub['site_id']  = $other;
		Store::insert_many( array( $main, $sub ) );

		$this->eraser->erase( $this->email(), 1 );

		$rows = $this->all_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( '1', (string) $other ), array_column( $rows, 'site_id' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( '', $row['ip'] );
			$this->assertSame( '', $row['ua_short'] );
			$this->assertSame( 'Erased user', $row['user_label'] );
		}
	}

	public function test_an_heir_of_a_deleted_users_content_leaves_no_login_behind(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site: on multisite wp_delete_user() only removes the user from the site.' );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$heir = $this->user();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_delete_user( self::factory()->user->create(), $heir );
		Recorder::flush();
		$this->assertNotEmpty( $this->all_rows(), 'The deletion was recorded.' );

		$this->eraser->erase( $this->email(), 1 );

		$this->assertStringNotContainsString( $this->login, (string) wp_json_encode( $this->all_rows(), JSON_UNESCAPED_UNICODE ), 'No row keeps the heir\'s login (#139).' );
	}

	/**
	 * Create the user being erased.
	 */
	private function user(): int {
		return self::factory()->user->create(
			array(
				'user_login'   => $this->login,
				'user_email'   => $this->email(),
				'display_name' => 'Erasable Person',
			)
		);
	}

	/**
	 * The email of the user being erased.
	 */
	private function email(): string {
		return $this->login . '@example.com';
	}

	/**
	 * An event the user being erased did.
	 *
	 * @param int                  $user_id   The user.
	 * @param array<string, mixed> $overrides Columns to set.
	 * @return array<string, mixed>
	 */
	private function mine( int $user_id, array $overrides = array() ): array {
		return $this->event(
			array_merge(
				array(
					'user_id'    => $user_id,
					'user_label' => 'Erasable Person',
					'ip'         => '198.51.100.7',
					'ua_short'   => 'Chrome on Windows',
				),
				$overrides
			)
		);
	}

	/**
	 * Every row of the table, oldest first, as the database holds it.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function all_rows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Store::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
