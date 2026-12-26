<?php
/**
 * The Statistics tab's figures (SPEC F17, §7 StoreStats).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreStats;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * StoreStats::window() counts local days, in three queries at most.
 */
class StoreStatsTest extends StoreTestCase {

	public function tear_down() {
		delete_option( 'timezone_string' );
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_events_on_three_days_count_per_day_and_type(): void {
		update_option( 'timezone_string', 'UTC' );
		Store::insert_many(
			array(
				$this->on_day( 0, 10 ),
				$this->on_day( 0, 11 ),
				$this->on_day( 0, 12, array( 'type' => 'plugin' ) ),
				$this->on_day( 1, 9 ),
				$this->on_day( 2, 9, array( 'type' => 'plugin' ) ),
			)
		);

		$stats = StoreStats::window( 7 );

		$this->assertCount( 7, $stats['days'] );
		$this->assertEquals(
			array(
				'post'   => 2,
				'plugin' => 1,
			),
			$stats['per_day'][ $this->day( 0 ) ]
		);
		$this->assertSame( array( 'post' => 1 ), $stats['per_day'][ $this->day( 1 ) ] );
		$this->assertSame( array(), $stats['per_day'][ $this->day( 3 ) ] );
		$this->assertSame(
			array(
				'post'   => 3,
				'plugin' => 2,
			),
			$stats['per_type']
		);
		$this->assertSame( 5, $stats['total'] );
		$this->assertSame( $this->day( 6 ), $stats['days'][0] );
		$this->assertSame( $this->day( 0 ), $stats['days'][6] );
	}

	public function test_window_of_seven_days_keeps_the_sixth_midnight_and_drops_the_eighth_day(): void {
		update_option( 'timezone_string', 'UTC' );
		Store::insert_many( array( $this->on_day( 6, 0 ), $this->on_day( 7, 23 ) ) );

		$this->assertSame( 1, StoreStats::window( 7 )['total'] );
	}

	public function test_the_window_never_goes_beyond_the_retention(): void {
		update_option( 'timezone_string', 'UTC' );
		$this->assertEmpty( Settings::update( array( 'retention_days' => 5 ) ) );

		$this->assertCount( 5, StoreStats::window( 30 )['days'] );
	}

	public function test_another_size_reads_as_thirty_days(): void {
		update_option( 'timezone_string', 'UTC' );

		$this->assertCount( 30, StoreStats::window( 12 )['days'] );
	}

	public function test_an_event_late_in_the_utc_day_is_on_the_next_local_day(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		// 23:30 UTC is 11:30 or 12:30 the next morning in Auckland.
		Store::insert_many( array( $this->event( array( 'ts' => $this->day( 3 ) . ' 23:30:00' ) ) ) );

		$stats = StoreStats::window( 7 );

		$this->assertSame( array( 'post' => 1 ), $stats['per_day'][ $this->day( 2 ) ] );
		$this->assertSame( array(), $stats['per_day'][ $this->day( 3 ) ] );
	}

	public function test_users_are_capped_at_ten_without_user_zero(): void {
		$events = array();
		for ( $id = 2; $id <= 13; $id++ ) {
			$events[] = $this->event(
				array(
					'user_id'    => $id,
					'user_label' => 'User ' . $id,
					'ts'         => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		for ( $i = 0; $i < 20; $i++ ) {
			$events[] = $this->event(
				array(
					'user_id'    => 0,
					'user_label' => 'WP-CLI',
					'ts'         => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		Store::insert_many( $events );

		$users = StoreStats::window( 7 )['users'];

		$this->assertCount( 10, $users );
		$this->assertNotContains( 0, array_column( $users, 'user_id' ) );
	}

	public function test_a_collapsed_failed_login_row_adds_its_count(): void {
		update_option( 'timezone_string', 'UTC' );
		Store::insert_many(
			array(
				$this->on_day(
					0,
					10,
					array(
						'type'   => 'auth',
						'action' => 'login_failed',
						'data'   => array( 'count' => 7 ),
					)
				),
				$this->on_day(
					0,
					11,
					array(
						'type'   => 'auth',
						'action' => 'login_failed',
						'data'   => array(),
					)
				),
				$this->on_day(
					0,
					12,
					array(
						'type'   => 'auth',
						'action' => 'login',
						'data'   => array( 'count' => 9 ),
					)
				),
			)
		);

		$fails = StoreStats::window( 7 )['failed_logins'];

		$this->assertSame( 8, $fails[ $this->day( 0 ) ] );
		$this->assertSame( 0, $fails[ $this->day( 1 ) ] );
	}

	public function test_no_events_give_zeros(): void {
		$stats = StoreStats::window( 7 );

		$this->assertSame( 0, $stats['total'] );
		$this->assertSame( array(), $stats['per_type'] );
		$this->assertSame( array(), $stats['users'] );
		$this->assertCount( 7, $stats['days'] );
		$this->assertSame( 0, array_sum( $stats['failed_logins'] ) );
	}

	public function test_a_missing_table_gives_null_quietly(): void {
		$this->drop_table();

		$this->expectOutputString( '' );
		$this->assertNull( StoreStats::window( 7 ) );
	}

	public function test_it_runs_three_queries_at_most(): void {
		Store::insert_many(
			array(
				$this->on_day(
					0,
					1,
					array(
						'type'   => 'auth',
						'action' => 'login_failed',
					)
				),
			)
		);
		$queries = array();
		$count   = static function ( $sql ) use ( &$queries ) {
			if ( str_contains( (string) $sql, Store::table() ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $count );

		StoreStats::window( 90 );

		remove_filter( 'query', $count );
		$this->assertCount( 3, $queries );
	}

	/**
	 * Another site's rows are not counted.
	 *
	 * @group ms-required
	 */
	public function test_another_sites_rows_are_not_counted_on_multisite(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		Store::insert_many(
			array(
				$this->on_day( 0, 1, array( 'site_id' => get_current_blog_id() ) ),
				$this->on_day( 0, 2, array( 'site_id' => $site ) ),
			)
		);

		$this->assertSame( 1, StoreStats::window( 7 )['total'] );
	}

	/**
	 * The UTC date of today minus a number of days (the site is on UTC in these tests).
	 *
	 * @param int $ago Days back.
	 */
	private function day( int $ago ): string {
		return gmdate( 'Y-m-d', strtotime( "-{$ago} days" ) );
	}

	/**
	 * An event on a UTC day, $ago days back, at an hour.
	 *
	 * @param int                  $ago       Days back.
	 * @param int                  $hour      Hour.
	 * @param array<string, mixed> $overrides Columns to set.
	 * @return array<string, mixed>
	 */
	private function on_day( int $ago, int $hour, array $overrides = array() ): array {
		return $this->event( array_merge( array( 'ts' => $this->day( $ago ) . sprintf( ' %02d:00:00', $hour ) ), $overrides ) );
	}
}
