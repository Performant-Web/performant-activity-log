<?php
/**
 * Diagnostics: the plain-text block for support (CORE C8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Diagnostics;
use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;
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
			'Last prune: not yet',
			'Keep events for: ',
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
		self::prime_core_network_options();

		$this->capture_queries();
		Diagnostics::text();

		$this->assertLessThanOrEqual( 4, count( $this->queries ), implode( "\n", $this->queries ) );
	}

	public function test_with_no_option_saved_every_setting_is_its_default() {
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );

		$text = Diagnostics::text();

		$lines = array(
			'Keep events for: 60 days (default)',
			'Keep at most: 10000 events (default)',
			'Show recent activity on the Dashboard: no (default)',
			'Ignored settings: 0 names (default)',
			'Only record these settings: 0 names (default)',
			'IP addresses: stored in full (default)',
		);
		$this->assertStringContainsString( "\nWeekly summary: no (default)\nWeekly summary address: admin email (default)\n", $text );
		$this->assertStringContainsString( "\n" . implode( "\n", $lines ) . "\n", $text );
		$this->assertStringNotContainsString( 'Settings: defaults', $text );
		$this->assertSame( count( Settings::DEFAULTS ), substr_count( $text, ' (default)' ) );
	}

	public function test_saved_settings_are_listed_by_value_and_a_list_only_by_its_count() {
		Settings::update(
			array(
				'retention_days'   => '30',
				'max_rows'         => '10000',
				'dashboard_widget' => '1',
				'ip_addresses'     => (string) Settings::IP_ANONYMISED,
				'ignored_options'  => "acme_secret_cache\nother_plugin_*\nthird_name",
				'recorded_options' => "only_this_one\nand_that_*\nlast_one",
			)
		);

		$text = Diagnostics::text();

		$lines = array(
			'Keep events for: 30 days',
			'Keep at most: 10000 events (default)',
			'Show recent activity on the Dashboard: yes',
			'Ignored settings: 3 names',
			'Only record these settings: 3 names',
			'IP addresses: anonymised',
		);
		$this->assertStringContainsString( "\n" . implode( "\n", $lines ) . "\n", $text );
		$this->assertStringNotContainsString( 'acme_secret_cache', $text );
		$this->assertStringNotContainsString( 'other_plugin_', $text );
		$this->assertStringNotContainsString( 'only_this_one', $text );
	}

	public function test_a_custom_summary_address_is_listed_as_custom_and_never_printed() {
		Settings::update(
			array(
				'weekly_summary' => '1',
				'summary_email'  => 'owner.private@example.org',
			)
		);

		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nWeekly summary: yes\nWeekly summary address: custom\n", $text );
		$this->assertStringNotContainsString( 'owner.private', $text );
	}

	/**
	 * The block stays within four queries, saved settings or not; on a single site the settings
	 * add none (the option is autoloaded, or known absent from the autoloaded options).
	 *
	 * @dataProvider saved_or_not
	 *
	 * @param bool $saved Whether the settings were saved.
	 */
	public function test_the_settings_add_no_query( bool $saved ) {
		$this->insert_every_type();
		if ( $saved ) {
			Settings::update( array( 'retention_days' => '30' ) );
		}
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( Settings::OPTION, 'options' );
		wp_get_theme();
		self::prime_core_network_options();

		$this->capture_queries();
		Diagnostics::text();

		$this->assertLessThanOrEqual( 4, count( $this->queries ), implode( "\n", $this->queries ) );
		foreach ( is_multisite() ? array() : $this->queries as $query ) {
			$this->assertStringNotContainsString( Settings::OPTION, $query );
		}
	}

	/**
	 * Settings saved, and not.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function saved_or_not(): array {
		return array(
			'never saved' => array( false ),
			'saved'       => array( true ),
		);
	}

	public function test_the_last_prune_is_read_from_the_pruner_status() {
		$this->assertStringContainsString( "\nLast prune: not yet\n", Diagnostics::text() );

		update_option(
			Pruner::STATUS_OPTION,
			array(
				'last_run' => gmmktime( 3, 4, 5, 12, 10, 2026 ),
				'deleted'  => 500,
				'rows'     => 12345,
				'oldest'   => '2026-03-03 08:00:00',
			),
			true
		);

		$this->assertStringContainsString( "\nLast prune: 2026-12-10 03:04:05 UTC, deleted 500, 12345 rows, oldest 2026-03-03 UTC\n", Diagnostics::text() );
	}

	public function test_a_prune_of_an_empty_table_says_oldest_none() {
		update_option(
			Pruner::STATUS_OPTION,
			array(
				'last_run' => gmmktime( 3, 4, 5, 12, 10, 2026 ),
				'deleted'  => 0,
				'rows'     => 0,
				'oldest'   => '',
			),
			true
		);

		$this->assertStringContainsString( "\nLast prune: 2026-12-10 03:04:05 UTC, deleted 0, 0 rows, oldest none\n", Diagnostics::text() );
	}

	public function test_the_system_events_are_overflow_only() {
		$this->insert_every_type();

		$this->capture_queries();
		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nSystem event: 2026-12-02 09:00:00 UTC, 3 more events in this request were not recorded.\n", $text );
		$this->assertStringNotContainsString( 'Pruned 12 events', $text );
		$system = array_values( preg_grep( "/'system'/", $this->queries ) );
		$this->assertCount( 1, $system );
		$this->assertStringNotContainsString( "'prune'", $system[0] );
	}

	public function test_the_last_prune_line_adds_no_query() {
		$this->insert_every_type();
		update_option(
			Pruner::STATUS_OPTION,
			array(
				'last_run' => time(),
				'deleted'  => 1,
				'rows'     => 2,
				'oldest'   => '2026-11-01 08:00:00',
			),
			true
		);
		wp_get_theme();
		self::prime_core_network_options();
		wp_load_alloptions();

		global $wpdb;
		$before = $wpdb->num_queries;
		$this->capture_queries();
		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nLast prune: ", $text );
		$this->assertLessThanOrEqual( 4, $wpdb->num_queries - $before, implode( "\n", $this->queries ) );
		foreach ( $this->queries as $query ) {
			$this->assertStringNotContainsString( Pruner::STATUS_OPTION, $query );
		}
	}

	/**
	 * On a network's other sites the prune never runs, so the line points to the main site.
	 *
	 * @group ms-required
	 */
	public function test_on_another_site_the_last_prune_is_the_main_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$text = Diagnostics::text();
		restore_current_blog();

		$this->assertStringContainsString( "\nLast prune: main site only\n", $text );
	}

	public function test_a_missing_table_is_reported_and_not_queried() {
		$this->drop_table();

		$this->capture_queries();
		$text = Diagnostics::text();

		$this->assertStringContainsString( "\nTable: missing\n", $text );
		$this->assertStringContainsString( "\nLast prune: not yet\n", $text );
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
	 * Load the network options WordPress loads on every multisite request (wp_load_core_site_options()),
	 * which the suite's cache flush between tests drops: `active_sitewide_plugins` is not a query in a
	 * real request.
	 */
	private static function prime_core_network_options(): void {
		if ( is_multisite() ) {
			wp_load_core_site_options();
		}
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
