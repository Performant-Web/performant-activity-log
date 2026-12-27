<?php
/**
 * Recorder: buffer in memory, write once at shutdown, fill in who and where, never break the site (SPEC §5.2, F6; issue #4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Recorder and perflog_record(): buffering, completion, masking and failures.
 */
class RecorderTest extends RecorderTestCase {

	public function test_recording_runs_no_query_and_the_flush_runs_one_insert() {
		global $wpdb;
		$queries = $wpdb->num_queries;
		perflog_record( $this->recordable( 'One' ) );
		perflog_record( $this->recordable( 'Two' ) );
		perflog_record( $this->recordable( 'Three' ) );
		$this->assertSame( $queries, $wpdb->num_queries );

		$this->assertSame( 10, has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
		$queries = $wpdb->num_queries;
		Recorder::flush();
		// Multisite reads the network settings ("IP addresses") once, at shutdown (SPEC §8, #33).
		$this->assertSame( is_multisite() ? 2 : 1, $wpdb->num_queries - $queries );
		$this->assertSame( array( 'Three', 'Two', 'One' ), array_column( Store::query()['rows'], 'summary' ) );
	}

	public function test_the_flush_empties_the_buffer_and_unhooks_itself() {
		perflog_record( $this->recordable( 'One' ) );
		Recorder::flush();
		Recorder::flush();

		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
		$this->assertSame( 1, Store::query()['total'] );
	}

	public function test_a_request_with_no_recorded_event_has_no_shutdown_callback() {
		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );

		perflog_record( $this->setting( '_transient_feed_1' ) );
		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
	}

	public function test_the_recorder_fills_in_when_who_and_where() {
		$user = self::factory()->user->create( array( 'display_name' => 'Ada Lovelace' ) );
		wp_set_current_user( $user );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

		$row = $this->record_one( $this->recordable( 'Saved' ) );

		$this->assertSame( $user, $row['user_id'] );
		$this->assertSame( 'Ada Lovelace', $row['user_label'] );
		$this->assertSame( '203.0.113.7', $row['ip'] );
		$this->assertSame( 'Chrome on Windows', $row['ua_short'] );
		$this->assertSame( get_current_blog_id(), $row['site_id'] );
		$this->assertLessThanOrEqual( 5, abs( time() - strtotime( $row['ts'] . ' UTC' ) ) );
	}

	public function test_given_who_is_kept() {
		$who = array(
			'user_id'    => 7,
			'user_label' => 'Importer',
		);
		$row = $this->record_one( $this->recordable( 'Saved', $who ) );

		$this->assertSame( 7, $row['user_id'] );
		$this->assertSame( 'Importer', $row['user_label'] );
	}

	public function test_without_a_user_the_label_is_system() {
		wp_set_current_user( 0 );
		$row = $this->record_one( $this->recordable( 'Saved' ) );

		$this->assertSame( 0, $row['user_id'] );
		$this->assertSame( 'System', $row['user_label'] );
	}

	public function test_an_event_without_where_keeps_no_address_or_browser() {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

		$without = $this->record_one( $this->recordable( 'Confirmed', array( 'where' => false ) ) );
		$with    = $this->record_one( $this->recordable( 'Saved' ) );

		$this->assertSame( array( '', '' ), array( $without['ip'], $without['ua_short'] ) );
		$this->assertSame( array( '203.0.113.7', 'Chrome on Windows' ), array( $with['ip'], $with['ua_short'] ) );
	}

	public function test_under_cron_the_label_is_cron_and_there_is_no_where() {
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		$_SERVER['HTTP_USER_AGENT'] = 'WordPress/6.8; https://example.com';
		$row                        = $this->record_one( $this->recordable( 'Ran' ) );

		$this->assertSame( 'Cron', $row['user_label'] );
		$this->assertSame( '', $row['ip'] );
		$this->assertSame( '', $row['ua_short'] );
	}

	public function test_the_label_names_wp_cli_before_cron_and_a_user_before_both() {
		// WP_CLI is a constant: once defined it would stay for every later test, so this checks the label rule directly.
		$this->assertSame( 'WP-CLI', Recorder::user_label( 0, true, true ) );
		$this->assertSame( 'Cron', Recorder::user_label( 0, false, true ) );
		$this->assertSame( 'System', Recorder::user_label( 0, false, false ) );

		$user = self::factory()->user->create( array( 'display_name' => 'Grace Hopper' ) );
		$this->assertSame( 'Grace Hopper', Recorder::user_label( $user, true, true ) );
	}

	public function test_the_ip_is_remote_addr_never_a_forwarded_header() {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
		$_SERVER['HTTP_CLIENT_IP']       = '198.51.100.2';

		$this->assertSame( '203.0.113.7', $this->record_one( $this->recordable( 'Saved' ) )['ip'] );
	}

	public function test_the_ip_goes_through_perflog_ip_and_must_stay_an_address() {
		add_filter( 'perflog_ip', static fn () => '203.0.113.0' );
		$this->assertSame( '203.0.113.0', $this->record_one( $this->recordable( 'One' ) )['ip'] );

		add_filter( 'perflog_ip', static fn () => 'not an address', 20 );
		$this->assertSame( '', $this->record_one( $this->recordable( 'Two' ) )['ip'] );
	}

	public function test_a_secret_in_a_setting_event_never_reaches_the_table() {
		global $wpdb;
		perflog_record(
			array(
				'type'        => 'setting',
				'action'      => 'updated',
				'object_type' => 'option',
				'object_id'   => 'payments_settings',
				'summary'     => 'Updated payments_settings',
				'data'        => array( 'api_key' => 'sk_live_abc' ),
			)
		);
		Recorder::flush();

		$this->assertSame( array( 'api_key' => '[masked]' ), Store::query()['rows'][0]['data'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE CONCAT_WS( " ", user_label, type, action, object_type, object_id, summary, data, ip, ua_short ) LIKE %s', Store::table(), '%sk_live_abc%' ) );
		$this->assertSame( '0', $found );
	}
	public function test_a_store_that_throws_does_not_fail_the_request() {
		$log = $this->capture_error_log();
		perflog_record( $this->recordable( 'Saved' ) );
		$throw = static function () {
			throw new \RuntimeException( 'database gone' );
		};
		add_filter( 'query', $throw );
		Recorder::flush();
		remove_filter( 'query', $throw );

		$this->assertStringContainsString( 'database gone', (string) file_get_contents( $log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
	}

	public function test_a_filter_that_throws_does_not_fail_the_request() {
		$log = $this->capture_error_log();
		add_filter(
			'perflog_ignore',
			static function () {
				throw new \RuntimeException( 'bad filter' );
			}
		);
		perflog_record( $this->recordable( 'Saved' ) );

		$this->assertStringContainsString( 'bad filter', (string) file_get_contents( $log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_a_working_flush_runs_one_query_and_notes_no_failure() {
		global $wpdb;
		perflog_record( $this->recordable( 'Saved' ) );
		$queries = $wpdb->num_queries;
		Recorder::flush();

		// On multisite the "IP addresses" network setting is one more read (SPEC §8, #33).
		$this->assertSame( is_multisite() ? 2 : 1, $wpdb->num_queries - $queries );
		$this->assertFalse( get_option( Recorder::WRITE_ERROR_OPTION ) );
	}

	public function test_a_failed_insert_is_noted_with_the_count_and_the_reason() {
		perflog_record( $this->recordable( 'One' ) );
		perflog_record( $this->recordable( 'Two' ) );
		$this->with_insert_failing( 'no_such_column', array( Recorder::class, 'flush' ) );

		$error = get_option( Recorder::WRITE_ERROR_OPTION );
		$this->assertIsArray( $error );
		$this->assertSame( 2, $error['dropped'] );
		$this->assertStringContainsString( 'no_such_column', $error['message'] );
		$this->assertLessThanOrEqual( 5, abs( time() - strtotime( $error['ts'] . ' UTC' ) ) );
		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
		$this->assertSame( 0, Store::query()['total'] );
	}

	public function test_two_failed_flushes_sum_the_count() {
		perflog_record( $this->recordable( 'One' ) );
		$this->with_insert_failing( 'no_such_column', array( Recorder::class, 'flush' ) );
		perflog_record( $this->recordable( 'Two' ) );
		perflog_record( $this->recordable( 'Three' ) );
		$this->with_insert_failing( 'no_such_column', array( Recorder::class, 'flush' ) );

		$this->assertSame( 3, get_option( Recorder::WRITE_ERROR_OPTION )['dropped'] );
	}

	public function test_a_failed_collapsed_event_is_counted() {
		Recorder::collapse( $this->recordable( 'Failed login' ), 600, static fn ( int $count ) => "$count failed logins" );
		$this->with_insert_failing( 'no_such_column', array( Recorder::class, 'flush' ) );

		$this->assertSame( 1, get_option( Recorder::WRITE_ERROR_OPTION )['dropped'] );
	}

	public function test_a_secret_in_the_reason_is_stored_masked() {
		// The key is built at runtime, as in MaskerTest, so the secret scan sees no key-shaped literal.
		perflog_record( $this->recordable( 'Saved' ) );
		$this->with_insert_failing( 'sk_live_' . str_repeat( 'Fake0', 6 ), array( Recorder::class, 'flush' ) );

		$message = get_option( Recorder::WRITE_ERROR_OPTION )['message'];
		$this->assertStringNotContainsString( 'sk_live_', $message );
		$this->assertStringContainsString( '[masked]', $message );
	}

	public function test_a_store_that_throws_is_noted() {
		$this->capture_error_log();
		perflog_record( $this->recordable( 'Saved' ) );
		$throw = static function ( $sql ) {
			if ( str_starts_with( (string) $sql, 'INSERT INTO `' . Store::table() . '`' ) ) {
				throw new \RuntimeException( 'database gone' );
			}
			return $sql;
		};
		add_filter( 'query', $throw );
		Recorder::flush();
		remove_filter( 'query', $throw );

		$error = get_option( Recorder::WRITE_ERROR_OPTION );
		$this->assertSame( 1, $error['dropped'] );
		$this->assertSame( 'database gone', $error['message'] );
	}

	public function test_with_the_table_missing_no_failure_is_noted() {
		$this->drop_table();
		perflog_record( $this->recordable( 'Saved' ) );
		$this->without_temporary_tables( array( Recorder::class, 'flush' ) );

		$this->assertFalse( get_option( Recorder::WRITE_ERROR_OPTION ) );
	}

	/**
	 * Run a callback with our INSERT naming a column the table does not have, as when the database
	 * refuses a write while the table exists.
	 *
	 * @param string   $column   The column to name instead of `ts`.
	 * @param callable $callback Callback.
	 */
	private function with_insert_failing( string $column, callable $callback ): void {
		$break = static function ( $sql ) use ( $column ) {
			return str_starts_with( (string) $sql, 'INSERT INTO `' . Store::table() . '` (ts,' )
				? str_replace( '(ts,', "({$column},", (string) $sql ) : $sql;
		};
		add_filter( 'query', $break );
		try {
			$callback();
		} finally {
			remove_filter( 'query', $break );
		}
	}

	public function test_the_stable_types_are_published() {
		$this->assertSame( array( 'auth', 'content', 'media', 'comment', 'taxonomy', 'menu', 'widget', 'user', 'plugin', 'theme', 'core', 'translation', 'site_editor', 'setting', 'woocommerce', 'network', 'privacy_request', 'site_health', 'email', 'system' ), Recorder::TYPES );
	}
}
