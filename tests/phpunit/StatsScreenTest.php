<?php
/**
 * The Statistics tab (SPEC F17): the window, the states and the permission.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\StatsScreen;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\StatsScreen and its tab in Admin\LogScreen.
 */
class StatsScreenTest extends StoreTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'timezone_string', 'UTC' );
		$this->assertEmpty( Settings::update( array( 'retention_days' => 365 ) ) );
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => StatsScreen::TAB,
		);
	}

	public function tear_down() {
		$_GET = array();
		delete_option( 'timezone_string' );
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		( new LogScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_the_tab_is_marked_current_between_log_and_settings(): void {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/tab=stats"[^>]*aria-current="page">Statistics<\/a>/', $html );
		$this->assertLessThan( strpos( $html, '>Settings</a>' ), strpos( $html, '>Statistics</a>' ) );
		$this->assertStringContainsString( 'nav-tab nav-tab-active', $html );
	}

	public function test_thirty_days_is_the_default_and_marked_current(): void {
		Store::insert_many( array( $this->event( array( 'ts' => gmdate( 'Y-m-d H:i:s' ) ) ) ) );

		$html = $this->render();

		$this->assertStringContainsString( '<h2>Last 30 days</h2>', $html );
		$this->assertMatchesRegularExpression( '/days=30"[^>]*aria-current="page">Last 30 days<\/a>/', $html );
		$this->assertStringContainsString( '<svg', $html );
		$this->assertStringContainsString( 'class="widefat striped', $html );
	}

	/**
	 * The days parameter picks the window.
	 *
	 * @dataProvider windows
	 *
	 * @param string $asked    The days parameter.
	 * @param int    $expected The window shown.
	 */
	public function test_the_days_parameter_picks_the_window( string $asked, int $expected ): void {
		$_GET['days'] = $asked;
		Store::insert_many( array( $this->event( array( 'ts' => gmdate( 'Y-m-d H:i:s' ) ) ) ) );

		$html = $this->render();

		$this->assertStringContainsString( "<h2>Last $expected days</h2>", $html );
		$this->assertMatchesRegularExpression( "/days=$expected\"[^>]*aria-current=\"page\"/", $html );
		$this->assertSame( 1, substr_count( $html, 'aria-current="page">Last' ) );
	}

	/**
	 * The parameter and the window it reads as.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function windows(): array {
		return array(
			'seven'  => array( '7', 7 ),
			'ninety' => array( '90', 90 ),
			'five'   => array( '5', 30 ),
			'junk'   => array( 'abc', 30 ),
		);
	}

	public function test_a_short_retention_is_said_in_the_heading(): void {
		$this->assertEmpty( Settings::update( array( 'retention_days' => 5 ) ) );
		Store::insert_many( array( $this->event( array( 'ts' => gmdate( 'Y-m-d H:i:s' ) ) ) ) );

		$this->assertStringContainsString( 'Last 5 days (the log keeps 5 days).', $this->render() );
	}

	public function test_no_events_says_so_instead_of_charts(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'No events in the last 30 days.', $html );
		$this->assertStringNotContainsString( '<svg', $html );
	}

	public function test_a_failed_read_says_so_and_links_to_support(): void {
		add_filter(
			'query',
			static fn( $sql ) => str_contains( (string) $sql, 'GROUP BY' ) ? 'SELECT nope FROM nowhere' : $sql
		);

		$html = $this->render();

		$this->assertStringContainsString( 'The statistics could not be read.', $html );
		$this->assertMatchesRegularExpression( '/tab=support">Copy diagnostics<\/a>/', $html );
	}

	public function test_a_missing_table_shows_the_log_notice(): void {
		$this->drop_table();

		$this->assertStringContainsString( 'The log table is missing.', $this->render() );
	}

	public function test_an_editor_gets_a_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		try {
			( new StatsScreen() )->render();
			$this->fail( 'render() should die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
	}
}
