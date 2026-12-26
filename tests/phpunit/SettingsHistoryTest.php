<?php
/**
 * Settings history (F19): the history view of one setting.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\SettingsHistory;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\SettingsHistory through the log screen.
 */
class SettingsHistoryTest extends StoreTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * A setting event.
	 *
	 * @param string $option Option name.
	 * @param string $before Old value.
	 * @param string $after  New value.
	 * @param string $ts     UTC time.
	 * @return array<string, mixed>
	 */
	private function setting( string $option, string $before, string $after, string $ts ): array {
		return $this->event(
			array(
				'ts'          => $ts,
				'type'        => 'setting',
				'action'      => 'updated',
				'object_type' => 'option',
				'object_id'   => $option,
				'user_label'  => 'editor-in-chief',
				'summary'     => 'Changed setting ' . $option,
				'data'        => array(
					'old' => $before,
					'new' => $after,
				),
			)
		);
	}

	/**
	 * The screen for a request.
	 *
	 * @param array<string, mixed> $request GET parameters besides `page`.
	 */
	private function render( array $request ): string {
		$_GET = array_merge( array( 'page' => LogScreen::SLUG ), $request );
		ob_start();
		( new LogScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_history_lists_only_that_options_events_newest_first_with_diffs(): void {
		Store::insert_many(
			array(
				$this->setting( 'blogname', 'aaa-old', 'bbb-mid', '2026-12-01 10:00:00' ),
				$this->setting( 'blogdescription', 'x1', 'x2', '2026-12-01 10:30:00' ),
				$this->setting( 'blogname', 'bbb-mid', 'ccc-new', '2026-12-01 10:00:00' ),
			)
		);

		$html = $this->render( array( 'history' => 'blogname' ) );

		$this->assertSame( 2, substr_count( $html, 'class="perflog-event"' ) );
		$this->assertStringNotContainsString( 'blogdescription', $html );
		$this->assertLessThan( strpos( $html, 'aaa-old' ), strpos( $html, 'ccc-new' ), 'Same second: higher id first.' );
		foreach ( array( 'aaa-old', 'bbb-mid', 'ccc-new', 'editor-in-chief' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringContainsString( 'History of the setting blogname.', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
	}

	public function test_an_invalid_history_value_is_no_filter(): void {
		Store::insert_many( array( $this->setting( 'blogname', 'a', 'b', '2026-12-01 10:00:00' ), $this->event() ) );

		foreach ( array( '', str_repeat( 'a', 192 ) ) as $value ) {
			$html = $this->render( array( 'history' => $value ) );
			$this->assertSame( 2, substr_count( $html, 'class="perflog-event"' ) );
			$this->assertStringNotContainsString( 'History of the setting', $html );
		}
		$this->assertSame( '', SettingsHistory::option_from( array( 'history' => array( 'x' ) ) ) );
	}

	public function test_an_option_with_no_events_says_so(): void {
		$html = $this->render( array( 'history' => 'nothing_here' ) );

		$this->assertStringContainsString( 'No recorded changes for this setting.', $html );
		$this->assertStringNotContainsString( 'No events match these filters.', $html );
	}

	public function test_paging_keeps_the_history_view(): void {
		$rows = array();
		for ( $i = 0; $i < 51; $i++ ) {
			$rows[] = $this->setting( 'blogname', "v$i", 'v' . ( $i + 1 ), '2026-12-01 10:00:00' );
		}
		Store::insert_many( $rows );

		$html = $this->render( array( 'history' => 'blogname' ) );

		$this->assertMatchesRegularExpression( '/href="[^"]*history=blogname[^"]*paged=2/', $html );
	}
}
