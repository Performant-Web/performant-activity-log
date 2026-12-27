<?php
/**
 * The weekly summary's figures (#196, SPEC F8, §7 StoreSummary).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreSummary;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * StoreSummary::week() counts the rows in the window only, in four queries at most.
 */
class StoreSummaryTest extends StoreTestCase {

	private const SINCE = '2026-12-01 00:00:00';
	private const UNTIL = '2026-12-07 23:59:59';

	/**
	 * Every query run while recording.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	public function tear_down() {
		remove_filter( 'query', array( $this, 'record_query' ) );
		parent::tear_down();
	}

	/**
	 * Keep each query (hooked on `query`).
	 *
	 * @param string $sql The query.
	 */
	public function record_query( $sql ) {
		$this->queries[] = (string) $sql;
		return $sql;
	}

	public function test_counts_per_type_include_only_the_window(): void {
		Store::insert_many(
			array(
				$this->event( array( 'ts' => self::SINCE ) ),
				$this->event( array( 'ts' => self::UNTIL ) ),
				$this->event( array( 'type' => 'plugin' ) ),
				$this->event( array( 'ts' => '2026-11-30 23:59:59' ) ),
				$this->event( array( 'ts' => '2026-12-08 00:00:00' ) ),
				$this->typed( 'theme', 'activated', array(), '2026-12-09 00:00:00' ),
			)
		);

		$week = StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertSame( 3, $week['total'] );
		$this->assertSame( array( 1, 2 ), array_values( $this->sorted( $week['types'] ) ) );
		$this->assertSame( array( 'plugin', 'post' ), array_keys( $this->sorted( $week['types'] ) ) );
	}

	public function test_failed_logins_add_up_each_rows_count(): void {
		Store::insert_many(
			array(
				$this->typed( 'auth', 'login_failed', array( 'count' => 1 ) ),
				$this->typed( 'auth', 'login_failed', array( 'count' => 4 ) ),
				$this->typed( 'auth', 'login_failed' ),
				$this->typed( 'auth', 'login', array( 'count' => 9 ) ),
				$this->typed( 'auth', 'login_failed', array( 'count' => 50 ), '2026-11-01 00:00:00' ),
			)
		);

		$this->assertSame( 6, StoreSummary::week( self::SINCE, self::UNTIL )['failed_logins'] );
	}

	public function test_users_are_the_five_most_active_without_user_zero(): void {
		$events = array();
		// User id, label, events.
		$users = array( array( 2, 'Bea', 3 ), array( 3, 'Cai', 5 ), array( 4, 'Ada', 3 ), array( 5, 'Eli', 1 ), array( 6, 'Dov', 2 ), array( 7, 'Fay', 4 ), array( 0, 'WP-CLI', 9 ) );
		foreach ( $users as [ $id, $label, $count ] ) {
			for ( $i = 0; $i < $count; $i++ ) {
				$events[] = $this->event(
					array(
						'user_id'    => $id,
						'user_label' => $label,
					)
				);
			}
		}
		Store::insert_many( $events );

		$this->assertSame(
			array( array( 'Cai', 5 ), array( 'Fay', 4 ), array( 'Ada', 3 ), array( 'Bea', 3 ), array( 'Dov', 2 ) ),
			StoreSummary::week( self::SINCE, self::UNTIL )['users']
		);
	}

	public function test_extensions_are_the_newest_twenty_with_name_and_version(): void {
		$events = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$events[] = $this->event(
				array(
					'type'   => 0 === $i % 5 ? 'theme' : 'plugin',
					'action' => 'updated',
					'ts'     => '2026-12-02 10:00:00',
					'data'   => array(
						'name'    => "Ext {$i}",
						'version' => "1.{$i}",
					),
				)
			);
		}
		Store::insert_many( $events );

		$extensions = StoreSummary::week( self::SINCE, self::UNTIL )['extensions'];

		$this->assertCount( 20, $extensions );
		// All share one ts, so the order of the tie is what is checked. Mutation runs: `id ASC` in
		// place of `id DESC` fails this test; removing `id DESC` survives it, because on InnoDB the
		// ts index read backwards gives the same order. So this test does not prove the id DESC term.
		$this->assertSame( array( 'theme', 'updated', 'Ext 25', '1.25' ), $extensions[0] );
		$this->assertSame( array( 'plugin', 'updated', 'Ext 24', '1.24' ), $extensions[1] );
		$this->assertSame( range( 25, 6 ), array_map( static fn( array $row ): int => (int) substr( $row[2], 4 ), $extensions ) );
	}

	public function test_an_empty_window_runs_one_query(): void {
		Store::insert_many( array( $this->event( array( 'ts' => '2026-11-01 00:00:00' ) ) ) );
		add_filter( 'query', array( $this, 'record_query' ) );

		$week = StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertCount( 1, $this->queries );
		$this->assertSame( 0, $week['total'] );
	}

	public function test_a_full_week_runs_four_queries_at_most(): void {
		Store::insert_many(
			array(
				$this->event(),
				$this->typed( 'auth', 'login_failed' ),
				$this->typed( 'plugin', 'activated', array( 'name' => 'A' ) ),
			)
		);
		add_filter( 'query', array( $this, 'record_query' ) );

		StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertCount( 4, $this->queries );
	}

	public function test_a_week_without_logins_or_extensions_skips_their_queries(): void {
		Store::insert_many( array( $this->event() ) );
		add_filter( 'query', array( $this, 'record_query' ) );

		StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertCount( 2, $this->queries, 'types and users only' );
	}

	public function test_a_week_with_logins_only_skips_the_extensions_query(): void {
		Store::insert_many( array( $this->typed( 'auth', 'login_failed' ) ) );
		add_filter( 'query', array( $this, 'record_query' ) );

		StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertCount( 3, $this->queries, 'types, failed logins and users' );
	}

	public function test_a_missing_table_gives_null_quietly(): void {
		$this->drop_table();

		$this->expectOutputString( '' );
		$this->assertNull( StoreSummary::week( self::SINCE, self::UNTIL ) );
	}

	/**
	 * Rows of every site in the network are counted.
	 *
	 * @group ms-required
	 */
	public function test_every_site_is_counted_on_multisite(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		Store::insert_many(
			array(
				$this->event( array( 'site_id' => 1 ) ),
				$this->event( array( 'site_id' => $site ) ),
				$this->event(
					array(
						'site_id' => $site,
						'type'    => 'plugin',
					)
				),
			)
		);

		$week = StoreSummary::week( self::SINCE, self::UNTIL );

		$this->assertSame( 3, $week['total'] );
		$this->assertSame( array( 1, 2 ), array_values( $this->sorted( $week['types'] ) ) );
		$this->assertSame( array( 'plugin', 'post' ), array_keys( $this->sorted( $week['types'] ) ) );
	}

	/**
	 * An event of a type and action, with data and a time.
	 *
	 * @param string               $type   Type.
	 * @param string               $action Action.
	 * @param array<string, mixed> $data   Data.
	 * @param string               $ts     UTC time.
	 * @return array<string, mixed>
	 */
	private function typed( string $type, string $action, array $data = array(), string $ts = '2026-12-01 10:00:00' ): array {
		return $this->event(
			array(
				'type'   => $type,
				'action' => $action,
				'data'   => $data,
				'ts'     => $ts,
			)
		);
	}

	/**
	 * Counts by type name, for comparing.
	 *
	 * @param array<string, int> $types Counts.
	 * @return array<string, int>
	 */
	private function sorted( array $types ): array {
		ksort( $types );
		return $types;
	}
}
