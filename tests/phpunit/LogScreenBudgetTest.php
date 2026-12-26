<?php
/**
 * The log screen's budget with 10,000 rows (SPEC §8): 5 queries or fewer for each view, plus the
 * empty and missing table. Server time under 300 ms is checked only in the `large` group
 * (bin/check --large), not per PR (factory DECISIONS row 109); the default run prints it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Listeners\Content;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\LogScreen::render() against the SPEC §8 budget for the default 10,000-row cap.
 */
class LogScreenBudgetTest extends StoreTestCase {

	private const ROWS        = 10000;
	private const MAX_QUERIES = 5;
	private const MAX_MS      = 300;
	private const RUNS        = 5;

	/** The newest event; the rows go back 60 days from here. */
	private const NEWEST = '2026-12-01 00:00:00';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	public function test_each_view_with_ten_thousand_rows_is_within_budget(): void {
		$this->seed();
		$report = "\nLog screen, 10,000 rows (median of " . self::RUNS . " renders; time recorded, not gated per PR: factory DECISIONS row 109):\n";
		foreach ( self::views() as $name => $request ) {
			list( $queries, $ms, $html ) = $this->measure( $request );
			$report                     .= sprintf( "  %-12s %6.1f ms  %d queries\n", $name, $ms, $queries );

			$this->assertLessThanOrEqual( self::MAX_QUERIES, $queries, "Queries for the $name view." );
			// All filters at once may match nothing; it still runs the row and count queries.
			$this->assertMatchesRegularExpression( '/class="perflog-event"|No events match these filters|No recorded changes for this setting/', $html, "The $name view renders." );
		}
		fwrite( STDERR, $report ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the numbers for the PR.
		global $wpdb;
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Wall-clock time is not a PR gate (factory DECISIONS row 109): this runs only with
	 * `bin/check --large`, never in dev-check.
	 *
	 * @group large
	 */
	public function test_each_view_renders_under_300_ms(): void {
		$this->seed();
		foreach ( self::views() as $name => $request ) {
			list( , $ms ) = $this->measure( $request );
			$this->assertLessThan( self::MAX_MS, $ms, "Server time for the $name view." );
		}
	}

	/**
	 * SPEC §8 (F16): the Role view adds the user-ID lookup, so 6 or fewer; the IP and the
	 * similar-events views add none.
	 */
	public function test_role_ip_and_similar_events_views_are_within_budget(): void {
		$this->seed();
		$views = array(
			'role'    => array( 6, array( 'role' => 'administrator' ) ),
			'ip'      => array( self::MAX_QUERIES, array( 'ip' => '203.0.113.0' ) ),
			'similar' => array(
				self::MAX_QUERIES,
				array(
					'type'         => 'content',
					'event_action' => 'updated',
					'object_type'  => 'post',
					'object_id'    => '42',
				),
			),
		);
		foreach ( $views as $name => list( $max, $request ) ) {
			list( $queries ) = $this->measure( $request );
			$this->assertLessThanOrEqual( $max, $queries, "Queries for the $name view." );
		}
	}

	/**
	 * SPEC §8 (F17): the table check and StoreStats' three queries.
	 */
	public function test_the_statistics_view_costs_four_queries_or_fewer(): void {
		$this->seed();
		foreach ( array( '7', '30', '90' ) as $days ) {
			list( $queries, , $html ) = $this->measure(
				array(
					'tab'  => 'stats',
					'days' => $days,
				)
			);
			$this->assertLessThanOrEqual( 4, $queries, "Queries for the $days-day Statistics view." );
			$this->assertStringContainsString( '<h2>Last', $html );
		}
	}

	public function test_empty_table_first_page_is_within_budget(): void {
		list( $queries, , $html ) = $this->measure( array() );

		$this->assertLessThanOrEqual( self::MAX_QUERIES, $queries );
		$this->assertStringContainsString( 'Nothing logged yet.', $html );
	}

	public function test_missing_table_shows_repair_and_runs_no_row_or_count_query(): void {
		$this->drop_table();
		$reads = array();
		$watch = static function ( $sql ) use ( &$reads ) {
			if ( preg_match( '/^\s*SELECT\b.*\bFROM\s+\S*perflog_events/is', (string) $sql ) ) {
				$reads[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		list( $queries, , $html ) = $this->measure( array() );
		remove_filter( 'query', $watch );

		$this->assertSame( array(), $reads );
		$this->assertLessThanOrEqual( self::MAX_QUERIES, $queries );
		$this->assertStringContainsString( 'The log table is missing.', $html );
	}

	/**
	 * The views SPEC §8 budgets, as GET parameters besides `page`.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function views(): array {
		return array(
			'first page'  => array(),
			'page 50'     => array( 'paged' => '50' ),
			'search'      => array( 's' => 'Event 12' ),
			'user'        => array( 'user_id' => '7' ),
			'type'        => array( 'type' => 'content' ),
			'object'      => array(
				'object_type' => 'post',
				'object_id'   => '42',
			),
			'history'     => array( 'history' => 'blogname' ),
			'date range'  => array(
				'from' => '2026-11-01',
				'to'   => '2026-11-10',
			),
			'all filters' => array(
				's'           => 'Event',
				'user_id'     => '7',
				'type'        => 'content',
				'object_type' => 'post',
				'object_id'   => '42',
				'from'        => '2026-10-02',
				'to'          => '2026-12-01',
			),
		);
	}

	/**
	 * Render the screen for a request: one warm-up, then RUNS timed renders.
	 *
	 * @param array<string, string> $request GET parameters besides `page`.
	 * @return array{0: int, 1: float, 2: string} The most queries any render ran, the median time in ms, and the HTML.
	 */
	private function measure( array $request ): array {
		global $wpdb;
		$_GET    = array_merge( array( 'page' => LogScreen::SLUG ), $request );
		$screen  = new LogScreen();
		$queries = 0;
		$times   = array();
		$html    = '';
		// A real request loads the autoloaded options while WordPress boots, before any screen; on
		// multisite the test's object cache can start without them, which is not the screen's query.
		wp_load_alloptions();
		for ( $run = 0; $run <= self::RUNS; $run++ ) {
			$before = $wpdb->num_queries;
			$start  = hrtime( true );
			ob_start();
			$screen->render();
			$html    = (string) ob_get_clean();
			$elapsed = ( hrtime( true ) - $start ) / 1e6;
			$queries = max( $queries, $wpdb->num_queries - $before );
			$times[] = $elapsed;
		}
		array_shift( $times ); // The warm-up.
		sort( $times );
		return array( $queries, $times[ intdiv( self::RUNS, 2 ) ], $html );
	}

	/**
	 * Fill the table: 10,000 rows over 60 days, 20 users, every type, a quarter with a diff, in
	 * chunks of 500, from a fixed seed.
	 */
	private function seed(): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand, WordPress.WP.AlternativeFunctions.rand_mt_rand -- a fixed seed, so every run measures the same rows.
		mt_srand( 10000 );
		$newest = (int) strtotime( self::NEWEST . ' UTC' );
		$span   = 60 * DAY_IN_SECONDS;
		$types  = Recorder::TYPES;
		for ( $done = 0; $done < self::ROWS; $done += 500 ) {
			$batch = array();
			for ( $i = $done; $i < $done + 500; $i++ ) {
				$user    = mt_rand( 1, 20 );
				$batch[] = $this->event(
					array(
						'ts'          => gmdate( 'Y-m-d H:i:s', $newest - mt_rand( 0, $span ) ),
						'user_id'     => $user,
						'user_label'  => 'user_' . $user,
						'type'        => $types[ $i % count( $types ) ],
						'object_type' => 0 === $i % 50 ? 'option' : 'post',
						'object_id'   => 0 === $i % 50 ? 'blogname' : (string) mt_rand( 1, 200 ),
						'summary'     => 'Event ' . $i,
						'data'        => 0 === mt_rand( 0, 3 ) ? self::with_diff( $i ) : array( 'option' => 'blogname' ),
					)
				);
			}
			Store::insert_many( $batch );
		}
		mt_srand();
		// phpcs:enable
	}

	/**
	 * A content edit's data with a title and text diff, as Listeners\Content stores it.
	 *
	 * @param int $i Event number.
	 * @return array<string, mixed>
	 */
	private static function with_diff( int $i ): array {
		$text = "<!-- wp:paragraph -->\n<p>Paragraph %s of event $i, with a few words to compare.</p>\n<!-- /wp:paragraph -->\n";
		return array(
			'post_type' => 'post',
			'changed'   => array( 'post_title', 'post_content' ),
			'diff'      => array(
				'post_title'   => Content::pair( "Old title $i", "New title $i" ),
				'post_content' => Content::pair( str_repeat( sprintf( $text, 'before' ), 5 ), str_repeat( sprintf( $text, 'after' ), 5 ) ),
			),
		);
	}
}
