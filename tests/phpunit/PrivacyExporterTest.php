<?php
/**
 * The personal-data exporter (#34): a user's events in Tools → Export Personal Data.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\PrivacyExporter;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers PrivacyExporter.
 */
class PrivacyExporterTest extends StoreTestCase {

	/**
	 * The exporter under test.
	 *
	 * @var PrivacyExporter
	 */
	private PrivacyExporter $exporter;

	/**
	 * A fresh email per test: dropping the table commits, so an earlier test's user can remain.
	 *
	 * @var string
	 */
	private string $email;

	public function set_up() {
		parent::set_up();
		$this->exporter = new PrivacyExporter();
		$this->email    = uniqid( 'perflog-export-', true ) . '@example.com';
	}

	public function test_the_exporter_is_listed_by_wordpress(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, applied as the export tool does.
		$this->assertArrayHasKey( PrivacyExporter::ID, $exporters );
		$this->assertSame( 'Activity log', $exporters[ PrivacyExporter::ID ]['exporter_friendly_name'] );
		$this->assertIsCallable( $exporters[ PrivacyExporter::ID ]['callback'] );
	}

	public function test_a_user_with_150_events_gets_two_pages_and_no_one_elses(): void {
		$user  = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$other = self::factory()->user->create();
		$this->seed( $user, 150 );
		$this->seed( $other, 3 );

		$first = $this->exporter->export( $this->email, 1 );
		$this->assertCount( 100, $first['data'] );
		$this->assertFalse( $first['done'] );

		$second = $this->exporter->export( $this->email, 2 );
		$this->assertCount( 50, $second['data'] );
		$this->assertTrue( $second['done'] );

		$ids = array_merge( array_column( $first['data'], 'item_id' ), array_column( $second['data'], 'item_id' ) );
		$this->assertCount( 150, array_unique( $ids ), 'Every event once, none of the other user\'s.' );
	}

	public function test_each_item_has_the_agreed_fields_and_not_data(): void {
		$user = self::factory()->user->create( array( 'user_email' => $this->email ) );
		Store::insert_many( array( $this->event( array( 'user_id' => $user ) ) ) );

		$items = $this->exporter->export( $this->email, 1 )['data'];
		$this->assertCount( 1, $items );
		$this->assertSame( 'perflog-activity', $items[0]['group_id'] );
		$this->assertSame( 'Activity log', $items[0]['group_label'] );

		$fields = array_column( $items[0]['data'], 'value', 'name' );
		$names  = array( 'When (UTC)', 'Type', 'Action', 'Summary', 'IP address', 'Browser' );
		if ( is_multisite() ) {
			$names = array( 'When (UTC)', 'Site', 'Type', 'Action', 'Summary', 'IP address', 'Browser' );
		}
		$this->assertSame( $names, array_keys( $fields ) );
		$this->assertSame( '2026-12-01 10:00:00', $fields['When (UTC)'] );
		$this->assertSame( 'post', $fields['Type'] );
		$this->assertSame( 'updated', $fields['Action'] );
		$this->assertSame( 'Updated “Hello world”', $fields['Summary'] );
		$this->assertSame( '203.0.113.0', $fields['IP address'] );
		$this->assertSame( 'Firefox on Linux', $fields['Browser'] );
		$this->assertStringNotContainsString( 'Hello world', (string) wp_json_encode( array_diff_key( $fields, array( 'Summary' => 1 ) ) ) );
	}

	public function test_an_email_that_matches_no_user_exports_nothing(): void {
		$this->seed( 0, 2 );
		$result = $this->exporter->export( 'nobody@example.com', 1 );
		$this->assertSame( array(), $result['data'] );
		$this->assertTrue( $result['done'] );
	}

	public function test_with_the_table_missing_it_exports_nothing_and_is_done(): void {
		$user = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$this->drop_table();
		$result = $this->exporter->export( $this->email, 1 );
		$this->assertSame( array(), $result['data'] );
		$this->assertTrue( $result['done'] );
	}

	/**
	 * Multisite only.
	 *
	 * @group ms-required
	 */
	public function test_events_from_every_site_are_exported(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user  = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$other = self::factory()->blog->create();
		$main  = $this->event( array( 'user_id' => $user ) );
		$sub   = $this->event( array( 'user_id' => $user ) );

		$main['site_id'] = 1;
		$sub['site_id']  = $other;
		Store::insert_many( array( $main, $sub ) );

		$items = $this->exporter->export( $this->email, 1 )['data'];
		$this->assertCount( 2, $items );
		$sites = array_map( static fn( $item ) => array_column( $item['data'], 'value', 'name' )['Site'], $items );
		$this->assertCount( 2, array_unique( $sites ) );
		$this->assertContains( get_site( $other )->domain . get_site( $other )->path, $sites );
	}

	public function test_another_users_login_is_left_out_of_the_summary(): void {
		$user  = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$login = 'bob' . wp_rand();
		$bob   = self::factory()->user->create( array( 'user_login' => $login ) );
		Store::insert_many(
			array(
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'user',
						'action'      => 'role_changed',
						'object_type' => 'user',
						'object_id'   => (string) $bob,
						'summary'     => "Changed {$login}’s role from Subscriber to Editor",
					)
				),
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'user',
						'action'      => 'password_changed',
						'object_type' => 'user',
						'object_id'   => (string) $bob,
						'summary'     => "Changed {$login}’s password",
						'ts'          => '2026-12-01 10:00:01',
					)
				),
			)
		);

		$summaries = $this->summaries( $this->exporter->export( $this->email, 1 )['data'] );
		$this->assertContains( 'Changed another user’s role from Subscriber to Editor', $summaries );
		$this->assertContains( 'Changed another user’s password', $summaries );
		foreach ( $summaries as $summary ) {
			$this->assertStringNotContainsString( $login, $summary );
		}
	}

	public function test_an_event_about_the_exported_user_keeps_their_own_login(): void {
		$user = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$own  = get_userdata( $user )->user_login;
		Store::insert_many(
			array(
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'user',
						'action'      => 'profile_updated',
						'object_type' => 'user',
						'object_id'   => (string) $user,
						'summary'     => "Updated {$own}’s profile",
					)
				),
			)
		);

		$this->assertSame( array( "Updated {$own}’s profile" ), $this->summaries( $this->exporter->export( $this->email, 1 )['data'] ) );
	}

	public function test_an_event_about_a_deleted_user_says_so_and_keeps_type_and_action(): void {
		$user = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$bob  = self::factory()->user->create();
		Store::insert_many(
			array(
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'user',
						'action'      => 'deleted',
						'object_type' => 'user',
						'object_id'   => (string) $bob,
						'summary'     => 'Deleted ' . get_userdata( $bob )->user_login,
					)
				),
			)
		);
		require_once ABSPATH . 'wp-admin/includes/user.php';
		// On multisite wp_delete_user() only removes the user from this site: the network delete is what deletes them.
		$deleted = is_multisite() ? wpmu_delete_user( $bob ) : wp_delete_user( $bob );
		$this->assertTrue( $deleted );
		$this->assertFalse( get_userdata( $bob ), 'The user must be gone before the export.' );

		$items  = $this->exporter->export( $this->email, 1 )['data'];
		$fields = array_column( $items[0]['data'], 'value', 'name' );
		$this->assertSame( 'An event about another user.', $fields['Summary'] );
		$this->assertSame( 'user', $fields['Type'] );
		$this->assertSame( 'deleted', $fields['Action'] );
	}

	public function test_a_login_inside_a_longer_word_is_not_replaced(): void {
		$user = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$al   = self::factory()->user->create( array( 'user_login' => 'al' ) );
		Store::insert_many(
			array(
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'user',
						'action'      => 'role_changed',
						'object_type' => 'user',
						'object_id'   => (string) $al,
						'summary'     => 'Removed al’s access to alpha.example',
					)
				),
			)
		);

		$this->assertSame(
			array( 'Removed another user’s access to alpha.example' ),
			$this->summaries( $this->exporter->export( $this->email, 1 )['data'] )
		);
	}

	public function test_rows_of_other_types_export_their_summary_unchanged(): void {
		$user  = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$bob   = self::factory()->user->create( array( 'user_login' => 'bob' . wp_rand() ) );
		$login = get_userdata( $bob )->user_login;
		Store::insert_many(
			array(
				$this->event(
					array(
						'user_id'     => $user,
						'type'        => 'post',
						'action'      => 'updated',
						'object_type' => 'post',
						'object_id'   => '42',
						'summary'     => "Updated “{$login}”",
					)
				),
			)
		);

		$this->assertSame( array( "Updated “{$login}”" ), $this->summaries( $this->exporter->export( $this->email, 1 )['data'] ) );
	}

	/**
	 * The Summary of each exported item.
	 *
	 * @param array<int, array<string, mixed>> $items Items, as export() gives them.
	 * @return string[]
	 */
	private function summaries( array $items ): array {
		return array_map( static fn( $item ) => array_column( $item['data'], 'value', 'name' )['Summary'], $items );
	}

	/**
	 * Write $count events for a user, one second apart.
	 *
	 * @param int $user_id User.
	 * @param int $count   How many.
	 */
	private function seed( int $user_id, int $count ): void {
		$events = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$events[] = $this->event(
				array(
					'user_id' => $user_id,
					'ts'      => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 10:00:00' ) + $i ),
				)
			);
		}
		Store::insert_many( $events );
	}
}
