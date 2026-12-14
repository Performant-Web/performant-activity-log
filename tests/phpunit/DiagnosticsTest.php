<?php
/**
 * Diagnostics: the plain-text block for support (CORE C8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Diagnostics;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends StoreTestCase {

	/**
	 * Queries run while capturing.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	public function test_the_block_has_every_line() {
		$this->insert_every_type();

		$text = Diagnostics::text();

		foreach ( array( '### WordPress', '### Performant Activity Log', '### Plugins', '### Problems' ) as $heading ) {
			$this->assertStringContainsString( "\n{$heading}\n", "\n{$text}" );
		}
		$lines = array(
			'WordPress: ' . get_bloginfo( 'version' ),
			'PHP: ' . PHP_VERSION,
			'Database: ',
			'Web server: ',
			'Multisite: ' . ( is_multisite() ? 'yes' : 'no' ),
			'Object cache drop-in: ',
			'Site: ' . wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'Version: ' . PERFLOG_VERSION,
			'DB version: ' . Store::DB_VERSION . ' (code ' . Store::DB_VERSION . ')',
			'Table: exists',
			'Rows: ' . ( count( Recorder::TYPES ) + 2 ),
			'Oldest: 2026-11-01 08:00:00 UTC',
			'Newest: 2026-12-02 09:00:00 UTC',
			'Settings: ',
			'WooCommerce: ',
			'Theme: ' . wp_get_theme()->get( 'Name' ),
			'System event: 2026-12-02 09:00:00 UTC, 3 more events in this request were not recorded.',
			'Problems: none found',
		);
		foreach ( $lines as $line ) {
			$this->assertStringContainsString( "\n{$line}", "\n{$text}" );
		}
		foreach ( explode( "\n", $text ) as $line ) {
			$this->assertMatchesRegularExpression( '/^(|### .+|[^:]+: .*)$/', $line );
		}
	}

	public function test_the_block_holds_nothing_personal() {
		$user = self::factory()->user->create(
			array(
				'user_login' => 'diag_person',
				'user_email' => 'diag.person@example.com',
			)
		);
		wp_set_current_user( $user );
		$this->insert_every_type();

		$text = Diagnostics::text();

		$this->assertStringNotContainsString( '@', $text );
		$this->assertDoesNotMatchRegularExpression( '/\b\d{1,3}(\.\d{1,3}){3}\b/', $text );
		$this->assertStringNotContainsString( '2001:db8', $text );
		$this->assertStringNotContainsString( 'diag_person', $text );
		$this->assertStringNotContainsString( 'Firefox', $text );
		$this->assertStringNotContainsString( 'Hello world', $text );
		$this->assertStringNotContainsString( 'private-object', $text );
		$this->assertStringNotContainsString( 'Someone else', $text );
		$home = wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#[a-z]+://[^\s,]*#i', $text, $urls );
		$this->assertSame( array( $home ), array_values( array_unique( $urls[0] ) ) );
	}

	public function test_the_block_costs_four_queries_or_fewer() {
		$this->insert_every_type();
		// Core's theme-root lookup: a query only when more than one theme directory is registered,
		// as the test suite does; a site with one (the usual case) makes none.
		wp_get_theme();

		$this->capture_queries();
		Diagnostics::text();

		$this->assertLessThanOrEqual( 4, count( $this->queries ), implode( "\n", $this->queries ) );
	}

	public function test_a_missing_table_is_reported_and_not_queried() {
		$this->drop_table();

		$this->capture_queries();
		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nTable: missing\n", $text );
		$this->assertStringNotContainsString( "\nRows:", $text );
		$this->assertMatchesRegularExpression( '/### Problems\n(.*\n)*Problem: the log table is missing/', $text );
		foreach ( $this->queries as $query ) {
			if ( 0 !== stripos( $query, 'SHOW TABLES' ) ) {
				$this->assertStringNotContainsString( Store::table(), $query );
			}
		}
	}

	public function test_a_db_version_behind_the_code_is_a_problem() {
		update_site_option( Store::VERSION_OPTION, '1' );

		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nDB version: 1 (code " . Store::DB_VERSION . ")\n", $text );
		$this->assertMatchesRegularExpression( '/### Problems\n(.*\n)*Problem: the database version 1 is behind ' . Store::DB_VERSION . '/', $text );
		$this->assertStringNotContainsString( 'Problems: none found', $text );
	}

	/**
	 * Record each query from now on.
	 */
	private function capture_queries(): void {
		add_filter(
			'query',
			function ( $query ) {
				$this->queries[] = $query;
				return $query;
			}
		);
	}

	/**
	 * One row of each type, full of personal data, plus two of our own system events.
	 */
	private function insert_every_type(): void {
		$events = array();
		foreach ( Recorder::TYPES as $type ) {
			$events[] = $this->event(
				array(
					'type'       => $type,
					'user_label' => 'diag_person',
					'summary'    => 'Someone else at diag.person@example.com changed https://elsewhere.example/page',
					'object_id'  => 'private-object',
					'ip'         => '198.51.100.7',
					'data'       => array( 'email' => 'diag.person@example.com' ),
				)
			);
		}
		$events[] = $this->event(
			array(
				'ts'      => '2026-11-01 08:00:00',
				'type'    => 'system',
				'action'  => 'prune',
				'summary' => 'Pruned 12 events older than 90 days.',
				'ip'      => '2001:db8::1',
			)
		);
		$events[] = $this->event(
			array(
				'ts'      => '2026-12-02 09:00:00',
				'type'    => 'system',
				'action'  => 'overflow',
				'summary' => '3 more events in this request were not recorded.',
			)
		);
		Store::insert_many( $events );
	}
}
