<?php
/**
 * WriteError: the failed-write note kept for the log screen (SPEC §7, issue #131).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\WriteError;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers WriteError::note() on its own, without a flush.
 */
class WriteErrorTest extends RecorderTestCase {

	public function test_the_option_name_is_unchanged_and_the_recorder_constant_is_an_alias() {
		$this->assertSame( 'perflog_write_error', WriteError::OPTION );
		$this->assertSame( WriteError::OPTION, Recorder::WRITE_ERROR_OPTION );
	}

	public function test_a_note_for_nothing_dropped_writes_nothing() {
		WriteError::note( 0, 'no_such_column' );

		$this->assertFalse( get_option( WriteError::OPTION ) );
	}

	public function test_two_notes_sum_their_counts() {
		WriteError::note( 2, 'first' );
		WriteError::note( 1, 'second' );

		$error = get_option( WriteError::OPTION );
		$this->assertSame( 3, $error['dropped'] );
		$this->assertSame( 'second', $error['message'] );
	}

	public function test_a_missing_table_writes_nothing() {
		$this->drop_table();
		WriteError::note( 1, 'no such table' );

		$this->assertFalse( get_option( WriteError::OPTION ) );
	}

	public function test_the_stored_reason_is_masked_and_at_most_255_characters() {
		// The key is built at runtime, as in MaskerTest, so the secret scan sees no key-shaped literal.
		WriteError::note( 1, 'sk_live_' . str_repeat( 'Fake0', 6 ) . str_repeat( 'x', 300 ) );

		$message = get_option( WriteError::OPTION )['message'];
		$this->assertStringNotContainsString( 'sk_live_', $message );
		$this->assertStringContainsString( '[masked]', $message );
		$this->assertLessThanOrEqual( 255, mb_strlen( $message, 'UTF-8' ) );
	}

	public function test_the_note_is_kept_in_utc_and_not_autoloaded() {
		WriteError::note( 1, 'refused' );

		$error = get_option( WriteError::OPTION );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $error['ts'] );
		$this->assertLessThan( 120, abs( time() - strtotime( $error['ts'] . ' UTC' ) ) );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", WriteError::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ) );
	}
}
