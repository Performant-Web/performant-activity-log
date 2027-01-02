<?php
/**
 * The daily prune (#32, SPEC §6 F3, §8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Pruner and the Store queries it runs.
 */
class PrunerTest extends StoreTestCase {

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
	}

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

	public function test_old_rows_go_in_three_bounded_deletes(): void {
		$this->seed( 1200, 61 );
		$this->seed( 100, 1 );

		$this->recording( static fn() => Pruner::run() );

		$this->assertSame( 100, $this->rows() );
		$this->assertCount( 3, $this->deletes() );
		$this->assertSame( 1200, Pruner::status()['deleted'] );
		$this->assertFalse( wp_next_scheduled( Pruner::HOOK ), 'Nothing left: no extra run.' );
	}

	public function test_rows_beyond_the_cap_go_and_the_newest_stay(): void {
		Settings::update( array( 'max_rows' => '1000' ) );
		$this->seed( 1700, 1 );
		global $wpdb;
		$newest = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . Store::table() ); // phpcs:ignore WordPress.DB

		$this->recording( static fn() => Pruner::run() );

		$this->assertSame( 1000, $this->rows() );
		$this->assertSame( $newest - 999, (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . Store::table() ) ); // phpcs:ignore WordPress.DB
		// The retention DELETE that finds nothing, then 500 and 200 beyond the cap.
		$this->assertCount( 3, $this->deletes() );
	}

	public function test_every_delete_is_bounded(): void {
		Settings::update( array( 'max_rows' => '1000' ) );
		$this->seed( 700, 61 );
		$this->seed( 1300, 1 );

		$this->recording( static fn() => Pruner::run() );

		$this->assertNotEmpty( $this->deletes() );
		foreach ( $this->deletes() as $sql ) {
			$this->assertMatchesRegularExpression( '/ WHERE .+ LIMIT 500$/', $sql );
		}
		$this->assertSame( 1000, $this->rows() );
	}

	public function test_a_run_out_of_time_comes_back_in_five_minutes(): void {
		$this->seed( 1200, 61 );

		Pruner::run( 0.0 );

		$this->assertSame( 700, $this->rows() );
		$next = wp_next_scheduled( Pruner::HOOK );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( time() + Pruner::RETRY_AFTER, $next, 5 );
	}

	public function test_with_the_table_missing_a_run_does_nothing(): void {
		$this->drop_table();
		global $wpdb;

		$this->recording( static fn() => Pruner::run() );

		$this->assertFalse( get_option( Pruner::STATUS_OPTION ) );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_a_failed_run_keeps_the_last_good_status(): void {
		$this->seed( 600, 61 );
		Pruner::run();
		$good = get_option( Pruner::STATUS_OPTION );
		$this->seed( 600, 61 );
		$break = static fn( $sql ) => str_starts_with( (string) $sql, 'DELETE FROM ' ) ? 'DELETE broken' : $sql;
		add_filter( 'query', $break );

		Pruner::run();

		remove_filter( 'query', $break );
		$this->assertSame( $good, get_option( Pruner::STATUS_OPTION ) );
	}

	public function test_the_status_holds_the_counts_after_a_run(): void {
		$this->seed( 10, 61 );
		$this->seed( 5, 3 );

		Pruner::run();

		$status = Pruner::status();
		$this->assertSame( 10, $status['deleted'] );
		$this->assertSame( 5, $status['rows'] );
		$this->assertSame( gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), substr( $status['oldest'], 0, 10 ) );
		$this->assertEqualsWithDelta( time(), $status['last_run'], 5 );
		$this->assertLessThan( 200, strlen( maybe_serialize( get_option( Pruner::STATUS_OPTION ) ) ) );
	}

	public function test_the_status_line_counts_the_log_before_any_prune(): void {
		$this->seed( 5, 3 );

		$this->assertSame( '5 events, oldest ' . wp_date( 'j F Y', time() - 3 * DAY_IN_SECONDS ) . ', not pruned yet', $this->status_line() );
	}

	public function test_an_empty_log_says_0_events_and_no_oldest(): void {
		$this->assertSame( '0 events, not pruned yet', $this->status_line() );
	}

	public function test_the_status_line_says_the_oldest_and_the_last_prune(): void {
		$this->seed( 5, 3 );
		$this->set_prune_status();

		$this->assertSame( '5 events, oldest ' . wp_date( 'j F Y', time() - 3 * DAY_IN_SECONDS ) . ', last pruned 2 hours ago (deleted 500)', $this->status_line() );
	}

	public function test_a_filtered_view_shows_the_prune_part_alone(): void {
		$this->seed( 5, 3 );

		$this->assertSame( 'Not pruned yet', $this->status_line( true ) );

		$this->set_prune_status();
		$this->assertSame( 'Last pruned 2 hours ago (deleted 500)', $this->status_line( true ) );
	}

	public function test_the_status_line_adds_no_query(): void {
		$this->seed( 5, 3 );
		$this->set_prune_status();
		$result = Store::query( array( 'per_page' => LogScreen::PER_PAGE ) );
		wp_load_alloptions(); // Warm, as on any page: the option is autoloaded.
		$this->queries = array();

		$this->recording( fn() => $this->render_status_html( $result, false ) );

		$this->assertSame( array(), $this->queries );
	}

	public function test_the_status_line_adds_the_last_prune_and_skips_oldest_past_one_page(): void {
		$this->seed( LogScreen::PER_PAGE + 1, 3 );
		$this->set_prune_status();

		$this->assertSame( '51 events, last pruned 2 hours ago (deleted 500)', $this->status_line() );
	}

	public function test_activation_schedules_daily_and_deactivation_clears(): void {
		$basename = plugin_basename( PERFLOG_FILE );

		$this->without_temporary_tables( static fn() => do_action( 'activate_' . $basename, false ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertSame( 'daily', wp_get_schedule( Pruner::HOOK ) );

		do_action( 'deactivate_' . $basename, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertFalse( wp_next_scheduled( Pruner::HOOK ) );
	}

	public function test_a_front_end_request_never_schedules_it(): void {
		foreach ( array( 'init', 'wp_loaded', 'wp', 'template_redirect', 'shutdown' ) as $hook ) {
			$this->assertFalse( has_action( $hook, array( Pruner::class, 'schedule' ) ), $hook );
		}
		$this->assertSame( 10, has_action( 'admin_init', array( Pruner::class, 'schedule' ) ) );
		$this->assertSame( 10, has_action( Pruner::HOOK, array( Pruner::class, 'run' ) ) );
	}

	/**
	 * Insert rows dated $days ago, in one statement.
	 *
	 * @param int $count Rows.
	 * @param int $days  Age in days.
	 */
	private function seed( int $count, int $days ): void {
		$ts = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		Store::insert_many( array_fill( 0, $count, $this->event( array( 'ts' => $ts ) ) ) );
	}

	/**
	 * Rows in the table.
	 */
	private function rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::table() ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run a callback with the queries recorded.
	 *
	 * @param callable $callback Callback.
	 * @return mixed Its result.
	 */
	private function recording( callable $callback ) {
		add_filter( 'query', array( $this, 'record_query' ) );
		try {
			return $callback();
		} finally {
			remove_filter( 'query', array( $this, 'record_query' ) );
		}
	}

	/**
	 * The recorded DELETE queries.
	 *
	 * @return string[]
	 */
	private function deletes(): array {
		return array_values( array_filter( $this->queries, static fn( $sql ) => 1 === preg_match( '/^\s*DELETE\b/i', $sql ) ) );
	}

	/**
	 * The status line's text, from the log screen.
	 *
	 * @param bool $filtered Whether the view is filtered.
	 */
	private function status_line( bool $filtered = false ): string {
		$html = $this->render_status_html( Store::query( array( 'per_page' => LogScreen::PER_PAGE ) ), $filtered );
		return preg_match( '/<p class="perflog-prune-status">(.*)<\/p>/', $html, $match ) ? html_entity_decode( $match[1] ) : '';
	}

	/**
	 * What LogScreen prints for the status line, given the table's query.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result   The table's query.
	 * @param bool                                                      $filtered Whether the view is filtered.
	 */
	private function render_status_html( array $result, bool $filtered ): string {
		$method = perflog_accessible( new \ReflectionMethod( LogScreen::class, 'render_status' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
			$method->setAccessible( true );
		}
		ob_start();
		$method->invoke( new LogScreen(), $result, $filtered );
		return (string) ob_get_clean();
	}

	/**
	 * A prune finished 2 hours ago, deleting 500 events.
	 */
	private function set_prune_status(): void {
		update_option(
			Pruner::STATUS_OPTION,
			array(
				'last_run' => time() - 2 * HOUR_IN_SECONDS,
				'deleted'  => 500,
				'rows'     => 7,
				'oldest'   => '2026-03-03 10:00:00',
			),
			true
		);
	}
}
