<?php
/**
 * The daily prune on multisite (#152, SPEC §5 Must never 4, §7 Pruner).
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
 * On a network the prune is scheduled and runs on the main site only, prunes the whole network
 * table with the network settings, and only the main site shows its status line.
 */
class PrunerMultisiteTest extends StoreTestCase {

	/**
	 * Every query run while recording.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	public function set_up() {
		parent::set_up();
		delete_option( Pruner::STATUS_OPTION );
		delete_site_option( Settings::OPTION );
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

	/**
	 * The daily event is scheduled on the main site; another site schedules nothing.
	 *
	 * @group ms-required
	 */
	public function test_it_is_scheduled_on_the_main_site_only(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();

		Pruner::schedule();
		$this->assertSame( 'daily', wp_get_schedule( Pruner::HOOK ) );

		switch_to_blog( $site );
		Pruner::schedule();
		$scheduled = wp_next_scheduled( Pruner::HOOK );
		restore_current_blog();

		$this->assertFalse( $scheduled );
	}

	/**
	 * One run on the main site deletes the old rows of every site and keeps the newer ones.
	 *
	 * @group ms-required
	 */
	public function test_one_run_on_the_main_site_prunes_every_site(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		$this->seed( 300, 61, 1 );
		$this->seed( 400, 61, $site );
		$this->seed( 20, 1, 1 );
		$this->seed( 30, 1, $site );

		$this->recording( static fn() => Pruner::run() );

		$this->assertSame( 20, $this->rows( 1 ) );
		$this->assertSame( 30, $this->rows( $site ) );
		$this->assertSame( 0, $this->rows_older_than( 60 ) );
		$this->assertSame( 700, Pruner::status()['deleted'] );
		$this->assertDeletesBounded();
	}

	/**
	 * The row cap is network-wide: the newest max_rows by id stay, whichever site they belong to.
	 *
	 * @group ms-required
	 */
	public function test_the_row_cap_counts_the_whole_network(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		Settings::update( array( 'max_rows' => '1000' ) );
		// Interleaved, so the oldest ids belong to both sites.
		for ( $round = 0; $round < 6; $round++ ) {
			$this->seed( 100, 1, 1 );
			$this->seed( 100, 1, $site );
		}
		$newest = $this->ids();
		rsort( $newest );
		$newest = array_slice( $newest, 0, 1000 );
		sort( $newest );

		$this->recording( static fn() => Pruner::run() );

		$this->assertSame( $newest, $this->ids() );
		$this->assertSame( 500, $this->rows( 1 ) );
		$this->assertSame( 500, $this->rows( $site ) );
		$this->assertSame( 200, Pruner::status()['deleted'] );
		$this->assertDeletesBounded();
	}

	/**
	 * The network option decides; a per-site perflog_settings option is ignored.
	 *
	 * @group ms-required
	 */
	public function test_the_network_setting_wins_over_a_site_option(): void {
		$this->skipWithoutMultisite();
		update_site_option( Settings::OPTION, array( 'retention_days' => 30 ) );
		update_option( Settings::OPTION, array( 'retention_days' => 1 ) );
		$this->seed( 10, 40, 1 );
		$this->seed( 15, 10, 1 );

		Pruner::run();

		$this->assertSame( 15, $this->rows( 1 ) );
		$this->assertSame( 0, $this->rows_older_than( 30 ) );
	}

	/**
	 * The Log tab shows the status line on the main site only.
	 *
	 * @group ms-required
	 */
	public function test_only_the_main_site_shows_the_status_line(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		$this->seed( 10, 61, $site );
		$this->seed( 5, 3, $site );
		$this->seed( 2, 2, 1 );

		Pruner::run();

		$this->assertMatchesRegularExpression( '/^2 events, oldest .+, last pruned .+ ago \(deleted 10\)$/', (string) $this->status_line() );

		switch_to_blog( $site );
		$line = $this->status_line();
		restore_current_blog();

		$this->assertNull( $line );
	}

	/**
	 * Insert rows dated $days ago for one site, in one statement.
	 *
	 * @param int $count   Rows.
	 * @param int $days    Age in days.
	 * @param int $site_id The site.
	 */
	private function seed( int $count, int $days, int $site_id ): void {
		$ts = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		Store::insert_many(
			array_fill(
				0,
				$count,
				$this->event(
					array(
						'ts'      => $ts,
						'site_id' => $site_id,
					)
				)
			)
		);
	}

	/**
	 * One site's rows in the network table.
	 *
	 * @param int $site_id The site.
	 */
	private function rows( int $site_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE site_id = %d', Store::table(), $site_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Rows of any site older than $days days.
	 *
	 * @param int $days Age in days.
	 */
	private function rows_older_than( int $days ): int {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ts < %s', Store::table(), $cutoff ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Every id in the table, ascending.
	 *
	 * @return int[]
	 */
	private function ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id', Store::table() ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run a callback with the queries recorded.
	 *
	 * @param callable $callback Callback.
	 */
	private function recording( callable $callback ): void {
		add_filter( 'query', array( $this, 'record_query' ) );
		try {
			$callback();
		} finally {
			remove_filter( 'query', array( $this, 'record_query' ) );
		}
	}

	/**
	 * Every recorded DELETE has a WHERE and LIMIT 500 (SPEC §8).
	 */
	private function assertDeletesBounded(): void {
		$deletes = array_filter( $this->queries, static fn( $sql ) => 1 === preg_match( '/^\s*DELETE\b/i', $sql ) );
		$this->assertNotEmpty( $deletes );
		foreach ( $deletes as $sql ) {
			$this->assertMatchesRegularExpression( '/ WHERE .+ LIMIT 500$/', $sql );
		}
	}

	/**
	 * The status line's text from the log screen on the current site, or null when there is none.
	 */
	private function status_line(): ?string {
		$method = perflog_accessible( new \ReflectionMethod( LogScreen::class, 'render_status' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
			$method->setAccessible( true );
		}
		ob_start();
		$method->invoke( new LogScreen(), Store::query( array( 'per_page' => LogScreen::PER_PAGE ) ), false );
		$html = (string) ob_get_clean();
		return preg_match( '/<p class="perflog-prune-status">(.*)<\/p>/', $html, $match ) ? html_entity_decode( $match[1] ) : null;
	}
}
