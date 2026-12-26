<?php
/**
 * SettingRestore: the restore rules and the recorded `restored_from` (F19; issue #252).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks.

use Performant\ActivityLog\Listeners\Settings as SettingsListener;
use Performant\ActivityLog\SettingRestore;
use Performant\ActivityLog\Settings;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers SettingRestore through real option writes and the real listener.
 */
class SettingRestoreTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		foreach ( array( 'added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option' ) as $hook ) {
			remove_all_actions( $hook );
		}
		( new SettingsListener() )->hook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->forget_buffer();
	}

	public function tear_down() {
		SettingsListener::restoring( null );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Write, flush, and return the newest row.
	 *
	 * @param callable $write The option write.
	 * @return array<string, mixed>
	 */
	private function logged( callable $write ): array {
		$this->forget_buffer();
		$write();
		return $this->flushed_rows()[0];
	}

	/**
	 * An `updated` row for my_option, "a" to "b".
	 *
	 * @return array<string, mixed>
	 */
	private function updated_row(): array {
		update_option( 'my_option', 'a' );
		return $this->logged( fn() => update_option( 'my_option', 'b' ) );
	}

	/**
	 * Restore with the hash of the current value, as the confirmation screen sends it.
	 *
	 * @param array<string, mixed> $row  The event.
	 * @param bool                 $network Whether it is a network option.
	 * @return array{restored: bool, message: string}
	 */
	private function restore( array $row, bool $network = false ): array {
		$hash = SettingRestore::current_hash( (string) $row['object_id'], $network );
		return SettingRestore::restore( (int) $row['id'], $hash );
	}

	/**
	 * Assert a refusal with this message, and the option unchanged.
	 *
	 * @param string                                 $message The reason.
	 * @param array{restored: bool, message: string} $result  restore()'s result.
	 * @param string                                 $option  The option.
	 * @param mixed                                  $before  Its value before.
	 */
	private function assertRefused( string $message, array $result, string $option, $before ): void {
		$this->assertSame(
			array(
				'restored' => false,
				'message'  => $message,
			),
			$result
		);
		$this->assertSame( $before, get_option( $option ) );
	}

	public function test_an_updated_row_restores_the_old_value_and_records_restored_from() {
		$row    = $this->updated_row();
		$result = $this->restore( $row );

		$this->assertSame(
			array(
				'restored' => true,
				'message'  => 'Changed setting my_option',
			),
			$result
		);
		$this->assertSame( 'a', get_option( 'my_option' ) );
		$rows = $this->flushed_rows();
		$this->assertSame( array( 'setting', 'updated' ), array( $rows[0]['type'], $rows[0]['action'] ) );
		$this->assertSame(
			array(
				'old'           => 'b',
				'new'           => 'a',
				'restored_from' => $row['id'],
			),
			$rows[0]['data']
		);
		$this->assertCount( 1, array_filter( $rows, fn( $r ) => isset( $r['data']['restored_from'] ) ) );

		// The restore is itself in the history and can be undone.
		$this->forget_buffer();
		$this->assertTrue( $this->restore( $rows[0] )['restored'] );
		$this->assertSame( 'b', get_option( 'my_option' ) );
		$this->assertSame( $rows[0]['id'], $this->flushed_rows()[0]['data']['restored_from'] );
	}

	public function test_a_deleted_row_restores_the_newest_earlier_value_with_add_option() {
		update_option( 'my_option', 'first' );
		update_option( 'my_option', 'second' );
		update_option( 'other_option', 'unrelated' );
		$this->flushed_rows();
		$row = $this->logged( fn() => delete_option( 'my_option' ) );
		$this->assertSame( 'deleted', $row['action'] );

		$result = $this->restore( $row );

		$this->assertSame(
			array(
				'restored' => true,
				'message'  => 'Added setting my_option',
			),
			$result
		);
		$this->assertSame( 'second', get_option( 'my_option' ) );
		$new = $this->flushed_rows()[0];
		$this->assertSame( array( 'added', $row['id'] ), array( $new['action'], $new['data']['restored_from'] ) );
	}

	public function test_an_array_value_round_trips_equal() {
		$value = array(
			'mode'  => 'on',
			'count' => 3,
			'list'  => array( 'x', 'y' ),
			'flag'  => false,
		);
		update_option( 'my_array_option', $value );
		$row = $this->logged( fn() => update_option( 'my_array_option', array( 'mode' => 'off' ) ) );

		$this->assertTrue( $this->restore( $row )['restored'] );
		$this->assertSame( $value, get_option( 'my_array_option' ) );
	}

	public function test_an_added_row_is_refused() {
		$row = $this->logged( fn() => add_option( 'my_option', 'a' ) );
		$this->assertRefused( "This change can't be restored.", $this->restore( $row ), 'my_option', 'a' );
	}

	public function test_a_content_row_is_refused() {
		$row = $this->record_one( $this->recordable( 'Edited a post' ) );
		$this->assertSame( "This change can't be restored.", SettingRestore::can_restore( $row ) );
		$this->assertFalse( SettingRestore::restore( (int) $row['id'], '' )['restored'] );
	}

	public function test_an_ignored_option_is_refused() {
		$row = $this->updated_row();
		Settings::update( array( 'ignored_options' => "my_option\n" ) );
		$this->assertRefused( 'This setting is not recorded.', $this->restore( $row ), 'my_option', 'b' );
	}

	public function test_an_option_outside_the_allow_list_is_refused() {
		$row = $this->updated_row();
		Settings::update( array( 'recorded_options' => "blogname\n" ) );
		$this->assertRefused( 'This setting is not recorded.', $this->restore( $row ), 'my_option', 'b' );
	}

	public function test_a_masked_side_is_refused() {
		$row                = $this->updated_row();
		$row['data']['old'] = array( 'nested' => array( 'key' => '[masked]' ) );
		$this->assertSame( "This value was masked, so it can't be restored.", SettingRestore::can_restore( $row ) );

		update_option( 'my_api_key', 'one' );
		$secret = $this->logged( fn() => update_option( 'my_api_key', 'two' ) );
		$this->assertRefused( "This value was masked, so it can't be restored.", $this->restore( $secret ), 'my_api_key', 'two' );
	}

	public function test_a_cut_side_is_refused() {
		update_option( 'my_big_option', 'small' );
		$row = $this->logged( fn() => update_option( 'my_big_option', str_repeat( 'x ', SettingsListener::MAX_BYTES ) ) );
		$this->assertTrue( $row['data']['new']['truncated'] );
		$this->assertRefused( "This value was too large to keep, so it can't be restored.", $this->restore( $row ), 'my_big_option', str_repeat( 'x ', SettingsListener::MAX_BYTES ) );
	}

	public function test_a_current_value_that_is_an_object_is_refused() {
		$row    = $this->updated_row();
		$object = (object) array( 'mode' => 'b' );
		remove_all_actions( 'updated_option' );
		update_option( 'my_option', $object );
		$this->assertSame( "This setting holds an object, so it can't be restored.", SettingRestore::can_restore( $row ) );
		$this->assertEquals( $object, get_option( 'my_option' ) );
	}

	public function test_an_unknown_event_is_refused() {
		update_option( 'my_option', 'b' );
		$this->assertRefused( 'This change is no longer in the log.', SettingRestore::restore( 999999, '' ), 'my_option', 'b' );
	}

	public function test_a_user_without_manage_options_is_refused() {
		$row = $this->updated_row();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertRefused( 'You are not allowed to restore this setting.', $this->restore( $row ), 'my_option', 'b' );
	}

	public function test_a_hash_that_no_longer_matches_is_refused() {
		$row  = $this->updated_row();
		$hash = SettingRestore::current_hash( 'my_option', false );
		update_option( 'my_option', 'c' );
		$this->assertRefused( 'The setting has changed since; review it.', SettingRestore::restore( (int) $row['id'], $hash ), 'my_option', 'c' );
	}

	public function test_a_value_equal_to_the_current_one_is_refused() {
		$row = $this->updated_row();
		update_option( 'my_option', 'a' );
		$this->assertRefused( 'The setting already has this value.', $this->restore( $row ), 'my_option', 'a' );
	}

	public function test_a_deleted_row_with_no_earlier_event_is_refused() {
		remove_all_actions( 'added_option' );
		add_option( 'my_option', 'unlogged' );
		$row = $this->logged( fn() => delete_option( 'my_option' ) );
		$this->assertSame( "The earlier value was not recorded, so it can't be restored.", $this->restore( $row )['message'] );
		$this->assertFalse( get_option( 'my_option' ) );
	}

	/**
	 * A network option.
	 *
	 * @group ms-required
	 */
	public function test_a_network_option_needs_manage_network_options_and_uses_update_site_option() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network options are multisite only.' );
		}
		update_site_option( 'my_network_option', 'a' );
		$row = $this->logged( fn() => update_site_option( 'my_network_option', 'b' ) );
		$this->assertTrue( $row['data']['network'] );

		// A site administrator who is not a super admin.
		$this->assertSame( 'You are not allowed to restore this setting.', $this->restore( $row, true )['message'] );
		$this->assertSame( 'b', get_site_option( 'my_network_option' ) );

		grant_super_admin( get_current_user_id() );
		$this->assertTrue( $this->restore( $row, true )['restored'] );
		$this->assertSame( 'a', get_site_option( 'my_network_option' ) );
		$new = $this->flushed_rows()[0];
		$this->assertSame( array( true, $row['id'] ), array( $new['data']['network'], $new['data']['restored_from'] ) );
	}
}
