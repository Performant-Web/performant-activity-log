<?php
/**
 * The large fixture (#39, SPEC §8, §9): the log screen and the prune on 200,000 rows.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreStats;

require_once __DIR__ . '/StoreTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/large-events.php';

/**
 * Builds tests/fixtures/large-events.php in the test table. Group `large`: left out of the default
 * run (phpunit.xml.dist); `bin/check --large` runs it.
 *
 * @group large
 */
class LargeFixtureTest extends StoreTestCase {

	private const MAX_QUERIES = 5;
	private const MAX_MS      = 600;
	private const RUNS        = 5;

	/** Prune runs allowed before the test gives up: 190,000 rows at 500 a DELETE. */
	private const MAX_PRUNE_RUNS = 40;

	/**
	 * Every query run while recording.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	public function set_up() {
		parent::set_up();
		delete_option( Pruner::STATUS_OPTION );
		wp_clear_scheduled_hook( Pruner::HOOK );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = array();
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

	public function test_the_fixture_is_the_same_rows_every_time(): void {
		$newest = (int) strtotime( PERFLOG_LARGE_FIXTURE_NEWEST . ' UTC' );
		$this->assertSame( perflog_large_fixture_times( $newest, 1000 ), perflog_large_fixture_times( $newest, 1000 ) );

		$this->assertSame( PERFLOG_LARGE_FIXTURE_ROWS, perflog_large_fixture_build( $newest ) );
		$first = perflog_large_fixture_checksum();
		perflog_large_fixture_clear();
		perflog_large_fixture_build( $newest );

		$this->assertSame( $first, perflog_large_fixture_checksum() );
		$this->assertSame( PERFLOG_LARGE_FIXTURE_ROWS, $first['rows'] );
	}

	public function test_each_view_of_the_log_screen_is_within_budget(): void {
		perflog_large_fixture_build( (int) strtotime( PERFLOG_LARGE_FIXTURE_NEWEST . ' UTC' ) );
		$views = array(
			'first page' => array(),
			'user'       => array( 'user_id' => '7' ),
			'type'       => array( 'type' => 'content' ),
			'search'     => array( 's' => 'Event 12345' ),
			'page 100'   => array( 'paged' => '100' ),
		);

		$report = "\nLog screen, 200,000 rows (median of " . self::RUNS . " renders):\n";
		foreach ( $views as $name => $request ) {
			list( $queries, $ms, $html ) = $this->measure( $request );
			$report                     .= sprintf( "  %-12s %6.1f ms  %d queries\n", $name, $ms, $queries );

			$this->assertLessThanOrEqual( self::MAX_QUERIES, $queries, "Queries for the $name view." );
			$this->assertLessThan( self::MAX_MS, $ms, "Server time for the $name view." );
			$this->assertStringContainsString( 'class="perflog-event"', $html, "The $name view shows events." );
		}
		fwrite( STDERR, $report ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the numbers for the PR.
		global $wpdb;
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_the_ninety_day_statistics_are_within_budget(): void {
		perflog_large_fixture_build( time() );
		Settings::update( array( 'retention_days' => 90 ) );
		StoreStats::window( 90 );

		$start = microtime( true );
		$stats = StoreStats::window( 90 );
		$ms    = ( microtime( true ) - $start ) * 1000;

		$this->assertNotNull( $stats );
		$this->assertGreaterThan( 0, $stats['total'] );
		$this->assertLessThan( self::MAX_MS, $ms );
	}

	public function test_the_ip_filter_is_within_budget_on_the_large_fixture(): void {
		perflog_large_fixture_build( (int) strtotime( PERFLOG_LARGE_FIXTURE_NEWEST . ' UTC' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ip = (string) $wpdb->get_var( $wpdb->prepare( "SELECT ip FROM %i WHERE ip <> '' LIMIT 1", Store::table() ) );
		$this->assertNotSame( '', $ip, 'The fixture stores addresses.' );

		list( $queries, $ms ) = $this->measure( array( 'ip' => $ip ) );

		fwrite( STDERR, sprintf( "\nIP filter, 200,000 rows: %.1f ms  %d queries\n", $ms, $queries ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the numbers for the PR.
		$this->assertLessThanOrEqual( self::MAX_QUERIES, $queries );
		$this->assertLessThan( self::MAX_MS, $ms );
	}

	public function test_the_prune_keeps_the_newest_ten_thousand_rows_of_the_last_sixty_days(): void {
		perflog_large_fixture_build( time() );
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keep = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ts >= %s ORDER BY id DESC LIMIT 10000', Store::table(), $cutoff ) );

		$runs    = 0;
		$slowest = 0.0;
		add_filter( 'query', array( $this, 'record_query' ) );
		do {
			wp_clear_scheduled_hook( Pruner::HOOK );
			$start = microtime( true );
			Pruner::run();
			$slowest = max( $slowest, microtime( true ) - $start );
			++$runs;
		} while ( false !== wp_next_scheduled( Pruner::HOOK ) && $runs < self::MAX_PRUNE_RUNS );
		remove_filter( 'query', array( $this, 'record_query' ) );

		$deletes = array_filter( $this->queries, static fn( $sql ) => 1 === preg_match( '/^\s*DELETE\b/i', $sql ) );
		fwrite( STDERR, sprintf( "\nPrune, 200,000 rows: %d run(s), %d DELETEs, slowest run %.1f s\n", $runs, count( $deletes ), $slowest ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the numbers for the PR.

		$this->assertFalse( wp_next_scheduled( Pruner::HOOK ), 'The prune finished.' );
		foreach ( $deletes as $sql ) {
			$this->assertMatchesRegularExpression( '/ WHERE .+ LIMIT 500$/', $sql );
		}
		// One batch past the deadline at most: a run stops at the first check after TIME_LIMIT.
		$this->assertLessThan( Pruner::TIME_LIMIT + 2, $slowest );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$left = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC', Store::table() ) );
		$this->assertCount( 10000, $left );
		$this->assertSame( $keep, $left );
		$this->assertSame( 10000, Pruner::status()['rows'] );
		$this->assertGreaterThanOrEqual( $cutoff, Pruner::status()['oldest'] );
	}

	/**
	 * Render the screen for a request: one warm-up, then RUNS timed renders (as LogScreenBudgetTest).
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
		wp_load_alloptions();
		for ( $run = 0; $run <= self::RUNS; $run++ ) {
			$before = $wpdb->num_queries;
			$start  = hrtime( true );
			ob_start();
			$screen->render();
			$html    = (string) ob_get_clean();
			$times[] = ( hrtime( true ) - $start ) / 1e6;
			$queries = max( $queries, $wpdb->num_queries - $before );
		}
		array_shift( $times ); // The warm-up.
		sort( $times );
		return array( $queries, $times[ intdiv( self::RUNS, 2 ) ], $html );
	}
}
