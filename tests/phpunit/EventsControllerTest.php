<?php
/**
 * The REST API (Rest\EventsController), through rest_do_request().
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Export;
use Performant\ActivityLog\Rest\EventsController;
use Performant\ActivityLog\Store;
use WP_REST_Request;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Rest\EventsController.
 */
class EventsControllerTest extends StoreTestCase {

	/**
	 * The REST server before the test.
	 *
	 * @var \WP_REST_Server|null
	 */
	private $server;

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * An editor.
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up() {
		parent::set_up();
		$this->server              = $GLOBALS['wp_rest_server'] ?? null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['wp_rest_server'] = new \WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->admin );
		Store::insert_many(
			array(
				$this->event(
					array(
						'summary' => 'one',
						'ts'      => '2026-12-01 09:00:00',
						'user_id' => $this->admin,
						'type'    => 'auth',
						'action'  => 'login',
						'ip'      => '10.0.0.1',
					)
				),
				$this->event(
					array(
						'summary' => 'two',
						'ts'      => '2026-12-02 09:00:00',
						'user_id' => $this->editor,
						'type'    => 'content',
						'action'  => 'edited',
						'ip'      => '10.0.0.2',
						'data'    => array( 'changed' => array( 'title' ) ),
					)
				),
				$this->event(
					array(
						'summary' => 'three',
						'ts'      => '2026-12-03 09:00:00',
						'user_id' => $this->admin,
						'type'    => 'content',
						'action'  => 'created',
						'ip'      => '10.0.0.1',
					)
				),
			)
		);
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	/**
	 * GET /events with parameters.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $route  Route.
	 */
	private function get( array $params = array(), string $route = '/performant-log/v1/events' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Summaries of a response's items.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return string[]
	 */
	private function summaries( \WP_REST_Response $response ): array {
		return array_column( $response->get_data(), 'summary' );
	}

	public function test_type_filters_newest_first_with_total() {
		$response = $this->get( array( 'type' => 'content' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'three', 'two' ), $this->summaries( $response ) );
		$this->assertSame( '2', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_per_page_over_100_is_a_400_naming_it() {
		$response = $this->get( array( 'per_page' => 101 ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'per_page', $response->get_data()['data']['params'] );
	}

	public function test_page_two_is_the_second_newest() {
		$response = $this->get(
			array(
				'page'     => 2,
				'per_page' => 1,
			)
		);
		$this->assertSame( array( 'two' ), $this->summaries( $response ) );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_role_ip_action_after_and_before_filter() {
		$this->assertSame( array( 'two' ), $this->summaries( $this->get( array( 'role' => 'editor' ) ) ) );
		$this->assertSame( array( 'three', 'one' ), $this->summaries( $this->get( array( 'ip' => '10.0.0.1' ) ) ) );
		$this->assertSame( array( 'one' ), $this->summaries( $this->get( array( 'action' => 'login' ) ) ) );
		$this->assertSame( array( 'three' ), $this->summaries( $this->get( array( 'after' => '2026-12-03T00:00:00Z' ) ) ) );
		$this->assertSame( array( 'one' ), $this->summaries( $this->get( array( 'before' => '2026-12-01T12:00:00+00:00' ) ) ) );
	}

	public function test_a_bad_role_ip_or_date_is_a_400() {
		foreach ( array(
			array( 'role' => 'nobody' ),
			array( 'ip' => 'not-an-ip' ),
			array( 'after' => 'yesterday' ),
			array( 'type' => 'Bad Type' ),
		) as $params ) {
			$this->assertSame( 400, $this->get( $params )->get_status(), wp_json_encode( $params ) );
		}
	}

	public function test_an_item_equals_the_exports_item() {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		Export::write( array( 'action' => 'edited' ), Export::JSON, $stream );
		rewind( $stream );
		$expected = json_decode( (string) stream_get_contents( $stream ), true );
		$actual   = json_decode( (string) wp_json_encode( $this->get( array( 'action' => 'edited' ) )->get_data() ), true );
		$this->assertSame( $expected, $actual );
	}

	public function test_a_single_event_and_an_unknown_id() {
		$id   = $this->get( array( 'action' => 'login' ) )->get_data()[0]['id'];
		$item = $this->get( array(), '/performant-log/v1/events/' . $id );
		$this->assertSame( 200, $item->get_status() );
		$this->assertSame( 'one', $item->get_data()['summary'] );
		$missing = $this->get( array(), '/performant-log/v1/events/999999' );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'perflog_event_not_found', $missing->get_data()['code'] );
	}

	public function test_no_match_is_an_empty_list() {
		$response = $this->get( array( 'type' => 'nothing' ) );
		$this->assertSame( array(), $response->get_data() );
		$this->assertSame( '0', $response->get_headers()['X-WP-Total'] );
	}

	public function test_an_editor_gets_403_and_no_rows() {
		wp_set_current_user( $this->editor );
		$response = $this->get();
		$this->assertSame( 403, $response->get_status() );
		$this->assertStringNotContainsString( 'one', (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_logged_out_gets_401() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}

	public function test_nothing_is_writable() {
		foreach ( array(
			'POST'   => '/performant-log/v1/events',
			'DELETE' => '/performant-log/v1/events/1',
			'PUT'    => '/performant-log/v1/events/1',
		) as $method => $route ) {
			$response = rest_do_request( new WP_REST_Request( $method, $route ) );
			$this->assertSame( 404, $response->get_status(), $method );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		}
	}

	public function test_a_missing_table_is_a_503() {
		$this->drop_table();
		$response = $this->get();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perflog_table_missing', $response->get_data()['code'] );
		$this->assertSame( 'The activity log table is missing.', $response->get_data()['message'] );
	}

	public function test_a_read_costs_two_queries_after_the_permission_check() {
		global $wpdb;
		$this->get(); // Warm caches (roles, user).
		$before = $wpdb->num_queries;
		$this->get( array( 'type' => 'content' ) );
		$this->assertSame( 2, $wpdb->num_queries - $before );
	}
}
