<?php
/**
 * Listeners\Auth: logins, logouts, failed logins collapsed per IP and user, password resets (F1, SPEC §7; issue #6).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Auth and Store::bump().
 */
class AuthListenerTest extends RecorderTestCase {

	/**
	 * The user the tests log in as.
	 *
	 * @var \WP_User
	 */
	private \WP_User $alice;

	public function set_up() {
		parent::set_up();
		$this->alice = self::factory()->user->create_and_get(
			array(
				'user_login' => 'alice',
				'user_email' => 'alice@example.com',
				'user_pass'  => 'correct horse',
			)
		);
		$this->forget_buffer();
	}

	public function test_a_login_is_an_auth_event_by_the_user() {
		do_action( 'wp_login', 'alice', $this->alice ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'auth', 'login', 'Logged in', 'user', (string) $this->alice->ID, $this->alice->ID ), $this->shape( $row ) );
	}

	public function test_a_logout_is_an_auth_event_by_the_user() {
		do_action( 'wp_logout', $this->alice->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'auth', 'logout', 'Logged out', 'user', (string) $this->alice->ID, $this->alice->ID ), $this->shape( $row ) );
	}

	public function test_a_failed_login_names_the_user_by_login_or_email() {
		wp_authenticate( 'alice@example.com', 'wrong' );
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'auth', 'login_failed', 'Failed login for alice', 'user', (string) $this->alice->ID, $this->alice->ID ), $this->shape( $row ) );
		$this->assertSame( 1, $row['data']['count'] );
	}

	public function test_a_failed_login_for_an_unknown_name_keeps_no_trace_of_it() {
		global $wpdb;
		wp_authenticate( 'hunter2-typed-as-name', 'wrong' );
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'auth', 'login_failed', 'Failed login for an unknown user', '', '', 0 ), $this->shape( $row ) );
		$raw = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i', Store::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringNotContainsString( 'hunter2', (string) wp_json_encode( $raw ) );
	}

	public function test_five_failures_in_ten_minutes_are_one_row_and_a_sixth_later_starts_another() {
		for ( $i = 0; $i < 5; $i++ ) {
			wp_authenticate( 'alice', 'wrong' );
			Recorder::flush();
		}
		$rows = Store::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( 5, $rows[0]['data']['count'] );
		$this->assertSame( 'Failed login for alice (5 times)', $rows[0]['summary'] );

		$this->age_rows( 601 );
		wp_authenticate( 'alice', 'wrong' );
		$rows = $this->flushed_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 1, 5 ), array( $rows[0]['data']['count'], $rows[1]['data']['count'] ) );
	}

	public function test_another_ip_or_another_user_has_its_own_row() {
		$bob = self::factory()->user->create( array( 'user_login' => 'bob' ) );
		$this->forget_buffer();
		wp_authenticate( 'alice', 'wrong' );
		Recorder::flush();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		wp_authenticate( 'alice', 'wrong' );
		Recorder::flush();
		wp_authenticate( 'bob', 'wrong' );
		$rows = $this->flushed_rows();

		$this->assertCount( 3, $rows );
		$this->assertSame( array( 1, 1, 1 ), array_map( static fn ( $row ) => $row['data']['count'], $rows ) );
		$this->assertSame( (string) $bob, $rows[0]['object_id'] );
	}

	public function test_a_failed_login_costs_two_queries_at_shutdown() {
		global $wpdb;
		wp_authenticate( 'alice', 'wrong' );
		$queries = $wpdb->num_queries;
		Recorder::flush();
		// Multisite reads the network settings ("IP addresses") once per request, at shutdown (SPEC §8, #33).
		$this->assertSame( is_multisite() ? 3 : 2, $wpdb->num_queries - $queries );

		wp_authenticate( 'alice', 'wrong' );
		$queries = $wpdb->num_queries;
		Recorder::flush();
		$this->assertSame( 2, $wpdb->num_queries - $queries );
	}

	public function test_a_reset_request_and_a_reset_are_auth_events() {
		do_action( 'retrieve_password', 'alice' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.
		do_action( 'after_password_reset', $this->alice, 'new secret pass' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.
		$rows = $this->flushed_rows();

		$this->assertSame( array( 'auth', 'password_reset', 'Reset the password for alice', 'user', (string) $this->alice->ID, $this->alice->ID ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'auth', 'password_reset_requested', 'Requested a password reset for alice', 'user', (string) $this->alice->ID, $this->alice->ID ), $this->shape( $rows[1] ) );
		$this->assertStringNotContainsString( 'new secret pass', (string) wp_json_encode( $rows ) );
	}

	/**
	 * The fields the issue lists, plus who.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'] );
	}

	/**
	 * Move every row back in time.
	 *
	 * @param int $seconds How far.
	 */
	private function age_rows( int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ts = %s', Store::table(), gmdate( 'Y-m-d H:i:s', time() - $seconds ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
