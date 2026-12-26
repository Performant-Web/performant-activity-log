<?php
/**
 * `wp performant-log list` (Cli\ListCommand): filters, formats, the limit and the errors, with the
 * WP-CLI stubs in tests/wp-cli-stubs.php.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Cli\ListCommand;
use Performant\ActivityLog\Store;
use WP_CLI\ExitException;

require_once __DIR__ . '/StoreTestCase.php';
require_once dirname( __DIR__ ) . '/wp-cli-stubs.php';

/**
 * Covers Cli\ListCommand.
 */
class ListCommandTest extends StoreTestCase {

	private const COLUMNS = array( 'id', 'ts', 'user', 'type', 'action', 'object_type', 'object_id', 'summary', 'ip' );

	/**
	 * A user with an email, "ada".
	 *
	 * @var int
	 */
	private int $ada;

	/**
	 * Another user, "bob".
	 *
	 * @var int
	 */
	private int $bob;

	public function set_up() {
		parent::set_up();
		$this->ada = self::factory()->user->create(
			array(
				'user_login' => 'ada',
				'user_email' => 'ada@example.com',
				'role'       => 'administrator',
			)
		);
		$this->bob = self::factory()->user->create(
			array(
				'user_login' => 'bob',
				'role'       => 'subscriber',
			)
		);
		Store::insert_many(
			array(
				$this->listed( 'a1', '2026-12-01 09:00:00', $this->ada, 'auth' ),
				$this->listed( 'b1', '2026-12-01 22:30:00', $this->bob, 'content' ),
				$this->listed( 'a2', '2026-12-02 09:00:00', $this->ada, 'content' ),
				$this->listed( 'b2', '2026-12-03 09:00:00', $this->bob, 'auth' ),
				$this->listed( 'a3', '2026-12-04 09:00:00', $this->ada, 'auth' ),
			)
		);
	}

	public function tear_down() {
		\WP_CLI::get_runner()->runtime_config = array();
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	/**
	 * An event by a user, of a type.
	 *
	 * @param string $summary Summary.
	 * @param string $ts      UTC time.
	 * @param int    $user_id User ID.
	 * @param string $type    Type.
	 * @return array<string, mixed>
	 */
	private function listed( string $summary, string $ts, int $user_id, string $type ): array {
		return $this->event(
			array(
				'summary'    => $summary,
				'ts'         => $ts,
				'user_id'    => $user_id,
				'user_label' => get_userdata( $user_id )->user_login,
				'type'       => $type,
			)
		);
	}

	/**
	 * Run the command and return what it printed. A `user` option goes where WP-CLI puts its global
	 * --user, not to the command.
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private function run_list( array $assoc_args ): string {
		\WP_CLI::get_runner()->runtime_config = array_intersect_key( $assoc_args, array( 'user' => true ) );
		unset( $assoc_args['user'] );
		ob_start();
		try {
			( new ListCommand() )( array(), $assoc_args );
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}

	/**
	 * The summaries the command lists as JSON, in order.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return string[]
	 */
	private function summaries( array $assoc_args ): array {
		$rows = json_decode( $this->run_list( array_merge( $assoc_args, array( 'format' => 'json' ) ) ), true );
		return array_column( $rows, 'summary' );
	}

	public function test_it_is_registered_only_under_wp_cli() {
		// The suite runs without WP-CLI: boot() has run, and added no command.
		$this->assertArrayNotHasKey( 'performant-log list', \WP_CLI::$commands );
		ListCommand::register();
		$this->assertSame( ListCommand::class, \WP_CLI::$commands['performant-log list'] );
	}

	public function test_no_filter_lists_every_row_newest_first() {
		$this->assertSame( array( 'a3', 'b2', 'a2', 'b1', 'a1' ), $this->summaries( array() ) );
	}

	public function test_user_matches_an_id_a_login_or_an_email() {
		$this->assertSame( array( 'a3', 'a2', 'a1' ), $this->summaries( array( 'user' => (string) $this->ada ) ) );
		$this->assertSame( array( 'b2', 'b1' ), $this->summaries( array( 'user' => 'bob' ) ) );
		$this->assertSame( array( 'a3', 'a2', 'a1' ), $this->summaries( array( 'user' => 'ada@example.com' ) ) );
	}

	public function test_role_lists_only_users_who_hold_it() {
		$this->assertSame( array( 'a3', 'a2', 'a1' ), $this->summaries( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'b2', 'b1' ), $this->summaries( array( 'role' => 'subscriber' ) ) );
	}

	public function test_a_role_nobody_holds_lists_no_rows() {
		$this->assertSame( array(), $this->summaries( array( 'role' => 'editor' ) ) );
	}

	public function test_ip_is_an_exact_match() {
		Store::insert_many(
			array(
				$this->event(
					array(
						'summary'    => 'elsewhere',
						'ts'         => '2026-12-05 09:00:00',
						'user_id'    => $this->bob,
						'user_label' => 'bob',
						'ip'         => '203.0.113.5',
					)
				),
			)
		);
		$this->assertSame( array( 'elsewhere' ), $this->summaries( array( 'ip' => '203.0.113.5' ) ) );
		$this->assertSame( array(), $this->summaries( array( 'ip' => '203.0.113.50' ) ) );
	}

	public function test_type_filters() {
		$this->assertSame( array( 'a3', 'b2', 'a1' ), $this->summaries( array( 'type' => 'auth' ) ) );
	}

	public function test_role_and_type_apply_together() {
		$this->assertSame(
			array( 'a3', 'a1' ),
			$this->summaries(
				array(
					'role' => 'administrator',
					'type' => 'auth',
				)
			)
		);
	}

	public function test_since_is_read_in_the_sites_timezone() {
		$this->assertSame( array( 'a3', 'b2', 'a2' ), $this->summaries( array( 'since' => '2026-12-02' ) ) );
		// Midnight in Berlin (UTC+1 in December) is 23:00 UTC the day before: b1 at 22:30 UTC is out.
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->assertSame( array( 'a3', 'b2', 'a2' ), $this->summaries( array( 'since' => '2026-12-02' ) ) );
		update_option( 'timezone_string', 'America/New_York' );
		$this->assertSame( array( 'a3', 'b2', 'a2', 'b1' ), $this->summaries( array( 'since' => '2026-12-01 12:00' ) ) );
	}

	public function test_since_accepts_a_relative_date() {
		Store::insert_many(
			array(
				$this->listed( 'eight days ago', gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ), $this->ada, 'system' ),
				$this->listed( 'now', gmdate( 'Y-m-d H:i:s' ), $this->ada, 'system' ),
			)
		);
		$this->assertSame(
			array( 'now' ),
			$this->summaries(
				array(
					'type'  => 'system',
					'since' => '-7 days',
				)
			)
		);
	}

	public function test_filters_combine() {
		$this->assertSame(
			array( 'a3' ),
			$this->summaries(
				array(
					'user'  => 'ada',
					'type'  => 'auth',
					'since' => '2026-12-02',
				)
			)
		);
	}

	public function test_json_has_the_listed_keys_and_utc_times() {
		$rows = json_decode( $this->run_list( array( 'format' => 'json' ) ), true );
		$this->assertIsArray( $rows );
		$this->assertSame( self::COLUMNS, array_keys( $rows[0] ) );
		$this->assertSame( '2026-12-04 09:00:00', $rows[0]['ts'] );
		$this->assertSame( 'ada', $rows[0]['user'] );
		$this->assertSame( '203.0.113.0', $rows[0]['ip'] );
	}

	public function test_csv_has_the_header_row() {
		$lines = explode( "\n", trim( $this->run_list( array( 'format' => 'csv' ) ) ) );
		$this->assertSame( implode( ',', self::COLUMNS ), $lines[0] );
		$this->assertCount( 6, $lines );
	}

	public function test_an_empty_result_is_no_rows() {
		$this->assertSame( array(), $this->summaries( array( 'type' => 'theme' ) ) );
		$this->assertSame( '[]', $this->run_list( array_merge( array( 'type' => 'theme' ), array( 'format' => 'json' ) ) ) );
		$this->assertSame( implode( ',', self::COLUMNS ), trim( $this->run_list( array_merge( array( 'type' => 'theme' ), array( 'format' => 'csv' ) ) ) ) );
	}

	public function test_limit_defaults_to_100_and_reads_past_one_page() {
		$events = array();
		for ( $i = 0; $i < 230; $i++ ) {
			$events[] = $this->listed( "x{$i}", '2026-11-01 00:00:00', $this->bob, 'system' );
		}
		Store::insert_many( $events );

		$this->assertCount( 100, $this->summaries( array() ) );
		$this->assertCount( 150, $this->summaries( array( 'limit' => '150' ) ) );
		$all = $this->summaries( array( 'limit' => '0' ) );
		$this->assertCount( 235, $all );
		$this->assertCount( 235, array_unique( $all ) );
	}

	/**
	 * Each bad option, and its message.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public function errors(): array {
		return array(
			'type'           => array( array( 'type' => 'Auth!' ), 'Invalid --type' ),
			'user'           => array( array( 'user' => 'nobody' ), 'No user matches --user=nobody' ),
			'user id'        => array( array( 'user' => '999999' ), 'No user matches --user=999999' ),
			'since'          => array( array( 'since' => 'not a date' ), 'Invalid --since' ),
			'role'           => array( array( 'role' => 'nope' ), 'Unknown --role=nope.' ),
			'ip'             => array( array( 'ip' => 'abc' ), 'Invalid --ip=abc: use an IPv4 or IPv6 address, as stored.' ),
			'limit negative' => array( array( 'limit' => '-1' ), 'Invalid --limit' ),
			'limit text'     => array( array( 'limit' => 'ten' ), 'Invalid --limit' ),
			'limit decimal'  => array( array( 'limit' => '1.5' ), 'Invalid --limit' ),
		);
	}

	/**
	 * A bad option stops the command.
	 *
	 * @dataProvider errors
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @param string                $message    Start of the message.
	 */
	public function test_a_bad_option_exits_1_and_writes_nothing( array $assoc_args, string $message ) {
		$this->assert_exits_1( $assoc_args, $message );
		$this->assertSame( 5, Store::query()['total'] );
	}

	public function test_a_missing_table_exits_1_and_points_to_repair() {
		$this->drop_table();
		$this->assert_exits_1( array(), 'The log table is missing. Open Tools → Activity Log and click Repair.' );
		$this->assertFalse( Store::exists() );
	}

	/**
	 * Assert the command stops with exit code 1 and a message that starts as given.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @param string                $message    Start of the message.
	 */
	private function assert_exits_1( array $assoc_args, string $message ): void {
		try {
			$this->run_list( $assoc_args );
		} catch ( ExitException $e ) {
			$this->assertSame( 1, $e->getCode() );
			$this->assertStringStartsWith( $message, $e->getMessage() );
			return;
		}
		$this->fail( 'The command did not exit.' );
	}
}
