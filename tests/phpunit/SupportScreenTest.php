<?php
/**
 * The Support tab (#47): Copy diagnostics in a read-only textarea, its permissions and its script.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\SupportScreen;
use Performant\ActivityLog\Diagnostics;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\SupportScreen and its tab link in Admin\LogScreen.
 */
class SupportScreenTest extends StoreTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => SupportScreen::TAB,
		);
	}

	public function tear_down() {
		$_GET = array();
		wp_dequeue_script( SupportScreen::HANDLE );
		wp_dequeue_style( LogScreen::HANDLE );
		wp_dequeue_script( LogScreen::HANDLE );
		parent::tear_down();
	}

	/**
	 * The log screen's HTML, which prints the tab.
	 */
	private function render(): string {
		ob_start();
		( new LogScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_the_tab_prints_the_block_in_a_readonly_textarea(): void {
		$html = $this->render();

		$this->assertStringContainsString( '<h2>Copy diagnostics</h2>', $html );
		$this->assertStringContainsString( 'Paste this into a support request.', $html );
		$this->assertStringContainsString( '<label for="perflog-diagnostics">Diagnostics</label>', $html );
		$this->assertStringContainsString( '<textarea id="perflog-diagnostics" readonly rows="20" class="large-text code">', $html );
		$this->assertStringContainsString( esc_textarea( Diagnostics::text() ), $html );
		$this->assertMatchesRegularExpression( '/<button type="button" class="button button-primary perflog-copy" data-copied="Diagnostics copied." data-fallback="Press Ctrl\+C \(Cmd\+C on a Mac\) to copy." hidden>Copy diagnostics<\/button>/', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'tab=support" aria-current="page">Support</a>', $html );
	}

	public function test_the_block_is_escaped(): void {
		// Diagnostics strips tags already; the textarea must not trust that.
		$html = SupportScreen::markup( "Theme: A & B\n</textarea><script>alert(1)</script>" );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Theme: A &amp; B', $html );
		$this->assertStringContainsString( '&lt;/textarea&gt;&lt;script&gt;', $html );
	}

	public function test_the_log_tab_does_not_build_the_block(): void {
		$_GET = array( 'page' => LogScreen::SLUG );
		Store::insert_many( array( $this->event() ) );

		$html = $this->render();

		$this->assertStringNotContainsString( 'perflog-diagnostics', $html );
		$this->assertStringContainsString( 'tab=support">Support</a>', $html );
	}

	public function test_without_the_capability_it_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		try {
			( new SupportScreen() )->render();
			$this->fail( 'render() should die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
	}

	public function test_the_script_loads_on_this_tab_only(): void {
		$screen = new SupportScreen();
		$ours   = get_plugin_page_hookname( LogScreen::SLUG, 'tools.php' );

		$screen->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( SupportScreen::HANDLE ) );

		$_GET = array( 'page' => LogScreen::SLUG );
		$screen->enqueue( $ours );
		$this->assertFalse( wp_script_is( SupportScreen::HANDLE ), 'Not on the Log tab.' );

		$_GET['tab'] = 'settings';
		$screen->enqueue( $ours );
		$this->assertFalse( wp_script_is( SupportScreen::HANDLE ), 'Not on the Settings tab.' );

		$_GET['tab'] = SupportScreen::TAB;
		$screen->enqueue( $ours );
		$this->assertTrue( wp_script_is( SupportScreen::HANDLE ) );
		$this->assertContains( 'wp-a11y', wp_scripts()->registered[ SupportScreen::HANDLE ]->deps );
	}

	public function test_the_missing_table_notice_links_to_the_tab(): void {
		$_GET = array( 'page' => LogScreen::SLUG );
		$this->drop_table();

		$html = $this->render();

		$this->assertStringContainsString( 'Repair', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=perflog&#038;tab=support">Copy diagnostics<\/a> for support/', $html );
	}

	public function test_with_the_table_missing_the_tab_still_shows_the_block(): void {
		$this->drop_table();

		$html = $this->render();

		$this->assertStringContainsString( 'Table: missing', $html );
		$this->assertStringNotContainsString( 'perflog-missing', $html );
	}
}
