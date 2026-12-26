<?php
/**
 * The export download: Export CSV and Export JSON on the log screen (F7, part 2).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\ExportHandler;
use Performant\ActivityLog\Admin\LogFilters;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\ExportHandler and LogFilters::values().
 */
class ExportHandlerTest extends StoreTestCase {

	private const BOM = "\xEF\xBB\xBF";

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Make the request: these GET parameters, with a valid nonce unless one is given.
	 *
	 * @param array<string, string> $get GET parameters.
	 */
	private function request( array $get ): void {
		$get     += array(
			'action'   => ExportHandler::ACTION,
			'_wpnonce' => wp_create_nonce( ExportHandler::ACTION ),
		);
		$_GET     = $get;
		$_REQUEST = $get;
	}

	/**
	 * Run the handler and return what it printed.
	 */
	private function send(): string {
		ob_start();
		try {
			ExportHandler::send();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}

	/**
	 * The HTTP status the handler dies with.
	 */
	private function died_with(): int {
		try {
			$this->send();
		} catch ( \WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'send() should die.' );
	}

	/**
	 * Seed user 2's `auth` events and user 1's `post` events.
	 */
	private function seed(): void {
		$events = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$events[] = $this->event(
				array(
					'user_id' => $i % 2 ? 2 : 1,
					'type'    => $i % 2 ? 'auth' : 'post',
					'summary' => "Event {$i}",
				)
			);
		}
		Store::insert_many( $events );
	}

	public function test_csv_for_an_administrator_with_a_nonce(): void {
		$this->seed();
		$this->request( array( 'format' => 'csv' ) );

		$output = $this->send();

		$this->assertStringStartsWith( self::BOM . "id,ts,user_id,user,type,action,object_type,object_id,summary,ip,browser,data\n", $output );
		$this->assertCount( 1 + 7, array_filter( explode( "\n", $output ) ) );
	}

	public function test_json_is_an_array(): void {
		$this->seed();
		$this->request( array( 'format' => 'json' ) );

		$items = json_decode( $this->send(), true );

		$this->assertIsArray( $items );
		$this->assertCount( 7, $items );
	}

	public function test_headers(): void {
		// A filter, not update_option( 'home' ): the test environment may pin the address with WP_HOME.
		$home = static fn(): string => 'https://shop.example.com';
		add_filter( 'home_url', $home );
		try {
			$csv  = ExportHandler::headers( 'csv' );
			$json = ExportHandler::headers( 'json' );
		} finally {
			remove_filter( 'home_url', $home );
		}

		$this->assertSame( 'text/csv; charset=utf-8', $csv['Content-Type'] );
		$this->assertSame( 'application/json; charset=utf-8', $json['Content-Type'] );
		$this->assertSame( 'nosniff', $csv['X-Content-Type-Options'] );
		$this->assertMatchesRegularExpression( '/^attachment; filename="activity-log-shop\.example\.com-\d{14}\.csv"$/', $csv['Content-Disposition'] );
		$this->assertMatchesRegularExpression( '/^attachment; filename="activity-log-shop\.example\.com-\d{14}\.json"$/', $json['Content-Disposition'] );
		$stamp = substr( $csv['Content-Disposition'], -19, 14 );
		$this->assertLessThan( 5, abs( time() - strtotime( $stamp . ' UTC' ) ), 'The time in the name is UTC.' );
	}

	public function test_a_subscriber_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->request( array( 'format' => 'csv' ) );

		$this->assertSame( 403, $this->died_with() );
	}

	public function test_a_bad_or_missing_nonce_is_refused(): void {
		$this->request(
			array(
				'format'   => 'csv',
				'_wpnonce' => 'not-a-nonce',
			)
		);
		$this->assertSame( 403, $this->died_with() );

		$this->request( array( 'format' => 'csv' ) );
		unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->assertSame( 403, $this->died_with() );
	}

	public function test_an_unknown_format_is_a_bad_request(): void {
		$this->request( array( 'format' => 'xml' ) );

		$this->assertSame( 400, $this->died_with() );
	}

	public function test_a_missing_table_redirects_to_the_log_tab(): void {
		$this->drop_table();
		$this->request( array( 'format' => 'csv' ) );
		$redirect = array();
		$stop     = static function ( $location, $status ) use ( &$redirect ) {
			$redirect = array( $location, $status );
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );

		try {
			$this->send();
			$this->fail( 'send() should redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop, 10 );
		}

		$this->assertSame( LogFilters::url(), $redirect[0] );
		$this->assertSame( 302, $redirect[1] );
	}

	public function test_the_filters_narrow_the_export(): void {
		$this->seed();
		$this->request(
			array(
				'format'  => 'json',
				'type'    => 'auth',
				'user_id' => '2',
			)
		);

		$items = json_decode( $this->send(), true );

		$this->assertCount( 4, $items );
		foreach ( $items as $item ) {
			$this->assertSame( 'auth', $item['type'] );
			$this->assertSame( 2, $item['user_id'] );
		}
	}

	public function test_the_url_carries_the_filters_and_a_nonce_but_no_page(): void {
		$filters = new LogFilters(
			array(
				's'           => 'hello world',
				'user_id'     => '2',
				'type'        => 'auth',
				'object_type' => 'post',
				'object_id'   => '42',
				'from'        => '2026-12-01',
				'to'          => '2026-12-02',
				'paged'       => '3',
			)
		);

		$url = ExportHandler::url( $filters, 'csv' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertStringStartsWith( admin_url( 'admin-post.php?' ), $url );
		$this->assertSame( 'perflog_export', $query['action'] );
		$this->assertSame( 'csv', $query['format'] );
		$this->assertSame( 'hello world', $query['s'] );
		$this->assertSame( '2', $query['user_id'] );
		$this->assertSame( 'auth', $query['type'] );
		$this->assertSame( 'post', $query['object_type'] );
		$this->assertSame( '42', $query['object_id'] );
		$this->assertSame( '2026-12-01', $query['from'] );
		$this->assertSame( '2026-12-02', $query['to'] );
		$this->assertArrayNotHasKey( 'paged', $query );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], 'perflog_export' ) );
	}

	/**
	 * Columns for an event by a user from an address.
	 *
	 * @param int    $user_id User ID.
	 * @param string $ip      Address.
	 * @param string $summary Summary.
	 * @return array<string, int|string>
	 */
	private static function mine( int $user_id, string $ip, string $summary ): array {
		return array(
			'user_id' => $user_id,
			'ip'      => $ip,
			'summary' => $summary,
		);
	}

	public function test_the_url_carries_role_ip_and_action_and_the_csv_has_only_the_matching_rows(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		Store::insert_many(
			array(
				$this->event( self::mine( $admin, '203.0.113.5', 'Keep me' ) ),
				$this->event( self::mine( $admin, '198.51.100.7', 'Wrong address' ) ),
				$this->event( self::mine( $editor, '203.0.113.5', 'Wrong role' ) ),
			)
		);
		$view  = array(
			'role'         => 'administrator',
			'ip'           => '203.0.113.5',
			'event_action' => 'updated',
		);
		$query = array();
		parse_str( (string) wp_parse_url( ExportHandler::url( new LogFilters( $view ), 'csv' ), PHP_URL_QUERY ), $query );

		$this->assertSame( 'perflog_export', $query['action'] );
		$this->assertSame( 'administrator', $query['role'] );
		$this->assertSame( '203.0.113.5', $query['ip'] );
		$this->assertSame( 'updated', $query['event_action'] );

		$this->request( array( 'format' => 'csv' ) + $view );
		$csv = $this->send();

		$this->assertStringContainsString( 'Keep me', $csv );
		$this->assertStringNotContainsString( 'Wrong address', $csv );
		$this->assertStringNotContainsString( 'Wrong role', $csv );
	}

	public function test_buttons_show_only_when_the_view_has_events(): void {
		$filters = new LogFilters( array( 'type' => 'auth' ) );

		ob_start();
		ExportHandler::render_buttons( $filters, 0 );
		$this->assertSame( '', ob_get_clean() );

		ob_start();
		ExportHandler::render_buttons( $filters, 3 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="perflog-export">', $html );
		$this->assertMatchesRegularExpression( '#<a class="button" href="[^"]*action=perflog_export[^"]*format=csv[^"]*type=auth[^"]*">Export CSV</a>#', $html );
		$this->assertMatchesRegularExpression( '#<a class="button" href="[^"]*format=json[^"]*">Export JSON</a>#', $html );
	}

	public function test_the_log_tab_shows_the_buttons(): void {
		$this->seed();
		$_GET = array( 'page' => 'perflog' );

		ob_start();
		( new \Performant\ActivityLog\Admin\LogScreen() )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Export CSV', $html );
		$this->assertStringContainsString( 'Export JSON', $html );
	}

	/**
	 * On a network, a subsite's export holds its own rows only.
	 *
	 * @group ms-required
	 */
	public function test_a_subsite_exports_its_own_rows_only(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();
		Store::insert_many( array( $this->event( array( 'summary' => 'Main site' ) ) ) );
		Store::insert_many(
			array(
				$this->event(
					array(
						'summary' => 'Subsite',
						'site_id' => $site,
					)
				),
			)
		);
		grant_super_admin( get_current_user_id() );

		switch_to_blog( $site );
		try {
			$this->request( array( 'format' => 'json' ) );
			$items = json_decode( $this->send(), true );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( array( 'Subsite' ), array_column( $items, 'summary' ) );
	}
}
