<?php
/**
 * Settings history (F19): the history view of one setting.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\SettingsHistory;
use Performant\ActivityLog\SettingRestore;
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
		delete_option( 'my_option' );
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

	/**
	 * Store an `updated` row for my_option, "a" to "b", and set the option to "b". Returns its ID.
	 */
	private function stored_change(): int {
		update_option( 'my_option', 'b' );
		Store::insert_many( array( $this->setting( 'my_option', 'a', 'b', '2026-12-01 10:00:00' ) ) );
		return (int) Store::query( array( 'object_id' => 'my_option' ) )['rows'][0]['id'];
	}

	/**
	 * Post the confirmation form and return the redirect, or the exception message when WordPress died.
	 *
	 * @param int    $id    Event ID.
	 * @param string $nonce The nonce.
	 * @param string $hash  The shown hash.
	 */
	private function post( int $id, string $nonce, string $hash ): string {
		$_POST    = array(
			'event_id'   => (string) $id,
			'shown_hash' => $hash,
		);
		$_REQUEST = array( '_wpnonce' => $nonce );
		$stop     = static function ( $location, $status ) {
			throw new \RuntimeException( esc_html( $status . ' ' . $location ) );
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );
		try {
			SettingsHistory::handle_restore();
			return 'no redirect';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop, 10 );
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	public function test_a_bad_nonce_answers_403_and_changes_nothing(): void {
		$id = $this->stored_change();

		$this->expectException( \WPDieException::class );
		try {
			$this->post( $id, 'bad', SettingRestore::current_hash( 'my_option', false ) );
		} finally {
			$this->assertSame( 'b', get_option( 'my_option' ) );
		}
	}

	public function test_without_the_capability_the_handler_answers_403(): void {
		$id = $this->stored_change();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->expectException( \WPDieException::class );
		try {
			$this->post( $id, wp_create_nonce( 'perflog_restore_setting_' . $id ), SettingRestore::current_hash( 'my_option', false ) );
		} finally {
			$this->assertSame( 'b', get_option( 'my_option' ) );
		}
	}

	public function test_a_refused_restore_redirects_to_the_history_with_the_reason(): void {
		$id = $this->stored_change();

		$result = $this->post( $id, wp_create_nonce( 'perflog_restore_setting_' . $id ), 'stale' );

		$this->assertStringStartsWith( '303 ', $result );
		$this->assertStringContainsString( 'history=my_option', $result );
		$this->assertStringContainsString( 'perflog_restored=0', $result );
		$this->assertSame( 'b', get_option( 'my_option' ) );
		$_GET = array( 'perflog_restored' => '0' );
		ob_start();
		SettingsHistory::render_notice();
		$this->assertStringContainsString( 'The setting has changed since; review it.', (string) ob_get_clean() );
	}

	public function test_a_good_restore_redirects_with_the_success_flag_and_writes_the_value(): void {
		$id = $this->stored_change();

		$result = $this->post( $id, wp_create_nonce( 'perflog_restore_setting_' . $id ), SettingRestore::current_hash( 'my_option', false ) );

		$this->assertStringStartsWith( '303 ', $result );
		$this->assertStringContainsString( 'perflog_restored=1', $result );
		$this->assertSame( 'a', get_option( 'my_option' ) );
		$_GET = array( 'perflog_restored' => '1' );
		ob_start();
		SettingsHistory::render_notice();
		$this->assertStringContainsString( 'Setting restored.', (string) ob_get_clean() );
	}

	public function test_the_confirmation_screen_shows_both_values_and_a_nonced_form(): void {
		$id = $this->stored_change();

		$html = $this->render( array( 'restore' => (string) $id ) );

		$this->assertStringContainsString( 'Current value', $html );
		$this->assertStringContainsString( 'Value to restore', $html );
		$this->assertStringContainsString( 'name="action" value="perflog_restore_setting"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'name="shown_hash" value="' . SettingRestore::current_hash( 'my_option', false ), $html );
	}

	public function test_the_confirmation_screen_for_a_masked_value_has_a_reason_and_no_form(): void {
		update_option( 'my_option', 'b' );
		Store::insert_many( array( $this->setting( 'my_option', '[masked]', '[masked]', '2026-12-01 10:00:00' ) ) );
		$id = (int) Store::query( array( 'object_id' => 'my_option' ) )['rows'][0]['id'];

		$html = $this->render( array( 'restore' => (string) $id ) );

		$this->assertStringContainsString( 'This value was masked, so it can&#039;t be restored.', $html );
		$this->assertStringNotContainsString( 'perflog_restore_setting', $html );
	}

	public function test_the_button_is_not_offered_for_a_masked_or_cut_side(): void {
		$at = '2026-12-01 10:00:00';
		$this->assertTrue( SettingsHistory::can_offer_restore( $this->setting( 'my_option', 'a', 'b', $at ) ) );
		$this->assertFalse( SettingsHistory::can_offer_restore( $this->setting( 'my_option', '[masked]', 'b', $at ) ) );
		$this->assertFalse( SettingsHistory::can_offer_restore( $this->setting( 'my_option', 'a', '[masked]', $at ) ) );

		$cut                = $this->setting( 'my_option', 'a', 'b', $at );
		$cut['data']['old'] = array(
			'truncated' => true,
			'hash'      => 'x',
		);
		$this->assertFalse( SettingsHistory::can_offer_restore( $cut ) );
	}

	/**
	 * Store an `updated` row for a network option, "a" to "b", and set it to "b". Returns its ID.
	 */
	private function stored_network_change(): int {
		update_site_option( 'my_network_option', 'b' );
		Store::insert_many(
			array(
				$this->event(
					array(
						'ts'          => '2026-12-01 10:00:00',
						'type'        => 'setting',
						'action'      => 'updated',
						'object_type' => 'option',
						'object_id'   => 'my_network_option',
						'summary'     => 'Changed setting my_network_option',
						'data'        => array(
							'old'     => 'a',
							'new'     => 'b',
							'network' => true,
						),
					)
				),
			)
		);
		return (int) Store::query(
			array(
				'object_id' => 'my_network_option',
				'network'   => true,
			)
		)['rows'][0]['id'];
	}

	/**
	 * A network option needs manage_network_options for the button; a site administrator gets none.
	 *
	 * @group ms-required
	 */
	public function test_a_network_row_gets_no_button_for_a_site_admin_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network options are multisite only.' );
		}
		$this->stored_network_change();
		$row = Store::query(
			array(
				'object_id' => 'my_network_option',
				'network'   => true,
			)
		)['rows'][0];

		$this->assertFalse( SettingsHistory::can_offer_restore( $row ) );

		grant_super_admin( get_current_user_id() );
		$this->assertTrue( SettingsHistory::can_offer_restore( $row ) );
	}

	/**
	 * The handler answers a site administrator 403 for a network option, and changes nothing.
	 *
	 * @group ms-required
	 */
	public function test_a_site_admin_gets_403_from_the_handler_for_a_network_option(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network options are multisite only.' );
		}
		$id = $this->stored_network_change();

		$this->expectException( \WPDieException::class );
		try {
			$this->post( $id, wp_create_nonce( 'perflog_restore_setting_' . $id ), SettingRestore::current_hash( 'my_network_option', true ) );
		} finally {
			$this->assertSame( 'b', get_site_option( 'my_network_option' ) );
		}
	}

	/**
	 * A super admin restores a network option through the handler, with the success flag.
	 *
	 * @group ms-required
	 */
	public function test_a_super_admin_restores_a_network_option_through_the_handler(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network options are multisite only.' );
		}
		$id = $this->stored_network_change();
		grant_super_admin( get_current_user_id() );

		$result = $this->post( $id, wp_create_nonce( 'perflog_restore_setting_' . $id ), SettingRestore::current_hash( 'my_network_option', true ) );

		$this->assertStringStartsWith( '303 ', $result );
		$this->assertStringContainsString( 'perflog_restored=1', $result );
		$this->assertSame( 'a', get_site_option( 'my_network_option' ) );
	}
}
