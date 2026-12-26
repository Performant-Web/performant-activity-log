<?php
/**
 * Store::query(): filters, search, paging, order, index use and the multisite scope.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreQuery;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Store::query() and StoreQuery.
 */
class StoreQueryTest extends StoreTestCase {

	public function set_up() {
		parent::set_up();
		Store::insert_many(
			array(
				$this->listed( 'a', '2026-12-01 09:00:00', 1, 'post', '7' ),
				$this->listed( 'b', '2026-12-02 09:00:00', 2, 'post', '8' ),
				$this->listed( 'c', '2026-12-03 09:00:00', 2, 'plugin', 'akismet/akismet.php' ),
				$this->listed( 'd 100% done', '2026-12-04 09:00:00', 1, 'option', 'blogname', 'editor_jo' ),
				$this->listed( 'e', '2026-12-04 09:00:00', 0, 'post', '7', 'WP-CLI' ),
			)
		);
	}

	/**
	 * An event whose type and object type are the same.
	 *
	 * @param string $summary    Summary.
	 * @param string $ts         UTC time.
	 * @param int    $user_id    User ID.
	 * @param string $type       Type and object type.
	 * @param string $object_id  Object ID.
	 * @param string $user_label User label.
	 * @return array<string, mixed>
	 */
	private function listed( string $summary, string $ts, int $user_id, string $type, string $object_id, string $user_label = 'admin' ): array {
		$event                = $this->event();
		$event['summary']     = $summary;
		$event['ts']          = $ts;
		$event['user_id']     = $user_id;
		$event['type']        = $type;
		$event['object_type'] = $type;
		$event['object_id']   = $object_id;
		$event['user_label']  = $user_label;
		return $event;
	}

	/**
	 * Two query arguments, as a key-value array.
	 *
	 * @param string $key1   First argument.
	 * @param mixed  $value1 Its value.
	 * @param string $key2   Second argument.
	 * @param mixed  $value2 Its value.
	 * @return array<string, mixed>
	 */
	private static function args( string $key1, $value1, string $key2, $value2 ): array {
		return array_merge( array( $key1 => $value1 ), array( $key2 => $value2 ) );
	}

	/**
	 * Summaries of the rows a query returns, in order.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return string[]
	 */
	private function summaries( array $args ): array {
		return array_column( Store::query( $args )['rows'], 'summary' );
	}

	public function test_newest_first_and_ties_by_id() {
		$this->assertSame( array( 'e', 'd 100% done', 'c', 'b', 'a' ), $this->summaries( array() ) );
		$this->assertSame( 5, Store::query()['total'] );
	}

	public function test_each_filter_alone() {
		$this->assertSame( array( 'c', 'b' ), $this->summaries( array( 'user_id' => 2 ) ) );
		$this->assertSame( array( 'e' ), $this->summaries( array( 'user_id' => 0 ) ) );
		$this->assertSame( array( 'e', 'b', 'a' ), $this->summaries( array( 'type' => 'post' ) ) );
		$this->assertSame( array( 'c' ), $this->summaries( array( 'object_type' => 'plugin' ) ) );
		$this->assertSame( array( 'd 100% done' ), $this->summaries( array( 'object_id' => 'blogname' ) ) );
		$this->assertSame( array( 'e', 'd 100% done', 'c' ), $this->summaries( array( 'since' => '2026-12-03 00:00:00' ) ) );
		$this->assertSame( array( 'b', 'a' ), $this->summaries( array( 'until' => '2026-12-02 09:00:00' ) ) );
	}

	public function test_user_ids_ip_and_action_filters() {
		$this->assertSame( array( 'c', 'b' ), $this->summaries( array( 'user_ids' => array( 2, 99 ) ) ) );
		$this->assertSame( array( 'e', 'd 100% done', 'a' ), $this->summaries( array( 'user_ids' => array( 0, 1 ) ) ) );
		$this->assertSame( array( 'd 100% done', 'a' ), $this->summaries( self::args( 'user_ids', array( 0, 1 ), 'user_id', 1 ) ) );
		$empty = Store::query( array( 'user_ids' => array() ) );
		$this->assertSame( array(), $empty['rows'] );
		$this->assertSame( 0, $empty['total'] );
	}

	public function test_ip_is_exact_and_action_pairs_with_type() {
		Store::insert_many(
			array(
				$this->event(
					array(
						'summary' => 'f',
						'ip'      => '203.0.113.5',
						'action'  => 'deleted',
						'ts'      => '2026-12-05 09:00:00',
					)
				),
			)
		);
		$this->assertSame( array( 'f' ), $this->summaries( array( 'ip' => '203.0.113.5' ) ) );
		$this->assertCount( 5, $this->summaries( array( 'ip' => '203.0.113.0' ) ) );
		$this->assertSame( array( 'f' ), $this->summaries( self::args( 'type', 'post', 'action', 'deleted' ) ) );
		$this->assertSame( array(), $this->summaries( self::args( 'type', 'plugin', 'action', 'deleted' ) ) );
	}

	public function test_quotes_in_values_are_prepared() {
		$this->assertSame( array(), $this->summaries( array( 'ip' => "' OR 1=1 --" ) ) );
		$this->assertSame( array(), $this->summaries( array( 'action' => "' OR 1=1 --" ) ) );
	}

	public function test_two_filters_together() {
		$this->assertSame( array( 'e', 'a' ), $this->summaries( self::args( 'object_type', 'post', 'object_id', '7' ) ) );
		$this->assertSame( array( 'b' ), $this->summaries( self::args( 'type', 'post', 'user_id', 2 ) ) );
		$result = Store::query( self::args( 'since', '2026-12-02 00:00:00', 'until', '2026-12-03 23:59:59' ) );
		$this->assertSame( array( 'c', 'b' ), array_column( $result['rows'], 'summary' ) );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_search_matches_the_summary_or_the_user_label_literally() {
		$this->assertSame( array( 'd 100% done' ), $this->summaries( array( 'search' => '100%' ) ) );
		$this->assertSame( array( 'd 100% done' ), $this->summaries( array( 'search' => 'editor_' ) ) );
		$this->assertSame( array( 'e' ), $this->summaries( array( 'search' => 'wp-cli' ) ) );
		$this->assertSame( array( 'd 100% done' ), $this->summaries( array( 'search' => '_' ) ) );
	}

	public function test_paging_and_the_total() {
		$page = Store::query( self::args( 'per_page', 2, 'page', 2 ) );
		$this->assertSame( array( 'c', 'b' ), array_column( $page['rows'], 'summary' ) );
		$this->assertSame( 5, $page['total'] );

		$this->assertSame( array( 'a' ), $this->summaries( self::args( 'per_page', 2, 'page', 3 ) ) );
		$this->assertSame( array(), $this->summaries( self::args( 'per_page', 2, 'page', 4 ) ) );
	}

	public function test_per_page_defaults_to_50_and_stops_at_100() {
		$this->assertStringContainsString( 'LIMIT 50 OFFSET 0', StoreQuery::rows_sql( 'events', array() ) );
		$this->assertStringContainsString( 'LIMIT 100 OFFSET 100', StoreQuery::rows_sql( 'events', self::args( 'per_page', 500, 'page', 2 ) ) );
	}

	public function test_query_runs_two_queries() {
		global $wpdb;
		$queries = $wpdb->num_queries;
		Store::query( array( 'type' => 'post' ) );
		$this->assertSame( 2, $wpdb->num_queries - $queries );
	}

	public function test_the_default_listing_and_each_filter_use_an_index() {
		global $wpdb;
		// Below about 10,000 rows MariaDB rightly prefers a scan; the budget that matters is 200k (SPEC §8).
		$this->fill( 10000 );
		$listings = array(
			'default'     => array(),
			'user_id'     => array( 'user_id' => 3 ),
			'type'        => array( 'type' => 'type-3' ),
			'object_type' => array( 'object_type' => 'object-3' ),
			'object_id'   => self::args( 'object_type', 'object-3', 'object_id', '33' ),
			'since'       => array( 'since' => '2026-12-11 00:00:00' ),
			'until'       => array( 'until' => '2026-01-02 00:00:00' ),
			'search'      => array( 'search' => 'Hello' ),
		);
		foreach ( $listings as $name => $args ) {
			$plan = $wpdb->get_row( 'EXPLAIN ' . StoreQuery::rows_sql( Store::table(), $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
			$this->assertNotEmpty( $plan['key'], $name . ': ' . wp_json_encode( $plan ) );
		}
	}

	/**
	 * Add varied rows so the optimizer has a real choice to make.
	 *
	 * @param int $count Rows to add.
	 */
	private function fill( int $count ): void {
		$events = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$events[] = $this->event(
				array(
					'ts'          => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) + $i * 3000 ),
					'user_id'     => $i % 50,
					'type'        => 'type-' . ( $i % 40 ),
					'object_type' => 'object-' . ( $i % 30 ),
					'object_id'   => (string) $i,
				)
			);
		}
		foreach ( array_chunk( $events, 1000 ) as $chunk ) {
			Store::insert_many( $chunk );
		}
		// Fresh statistics, as a live table has: InnoDB updates them in the background, later.
		$GLOBALS['wpdb']->query( 'ANALYZE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Rows carry their site; the network flag reads them all.
	 *
	 * @group ms-required
	 */
	public function test_rows_carry_their_site_and_query_reads_the_current_site_unless_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		Store::insert_many( array( $this->event( array( 'summary' => 'other site' ) ) ) );
		$this->assertSame( array( 'other site' ), $this->summaries( array() ) );
		$this->assertSame( $other, Store::query()['rows'][0]['site_id'] );
		restore_current_blog();

		$this->assertNotContains( 'other site', $this->summaries( array() ) );
		$this->assertSame( 5, Store::query()['total'] );
		$this->assertSame( 6, Store::query( array( 'network' => true ) )['total'] );
		$this->assertSame( array( 'other site' ), $this->summaries( self::args( 'network', true, 'search', 'other' ) ) );
	}
}
