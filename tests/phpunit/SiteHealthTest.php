<?php
/**
 * SiteHealth: our facts in Tools → Site Health → Info (CORE C8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Diagnostics;
use Performant\ActivityLog\Plugin;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\SiteHealth;
use Performant\ActivityLog\Store;
use ReflectionProperty;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers SiteHealth.
 */
class SiteHealthTest extends StoreTestCase {

	public function set_up() {
		parent::set_up();
		Store::insert_many(
			array(
				$this->event(
					array(
						'type'       => 'system',
						'action'     => 'overflow',
						'user_label' => 'health_person',
						'summary'    => '3 more events in this request were not recorded.',
						'ip'         => '198.51.100.7',
					)
				),
				$this->event(
					array(
						'user_label' => 'health_person',
						'summary'    => 'health.person@example.com changed https://elsewhere.example/page',
					)
				),
			)
		);
	}

	public function tear_down() {
		$this->set_booted( true );
		parent::tear_down();
	}

	public function test_boot_hooks_the_section_in_the_admin() {
		$this->boot_in_admin();

		$this->assertTrue( $this->is_hooked() );
		$this->assertArrayHasKey( SiteHealth::SECTION, apply_filters( 'debug_information', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, applied as the Info tab does.
	}

	public function test_the_filter_is_not_added_on_the_front_end() {
		// The suite boots the plugin on a front-end request.
		$this->assertFalse( is_admin() );
		$this->assertFalse( $this->is_hooked() );
	}

	public function test_the_section_has_every_fact_the_block_prints() {
		$section = ( new SiteHealth() )->add_section( array( 'wp-core' => array() ) );

		$this->assertArrayHasKey( 'wp-core', $section );
		$ours = $section[ SiteHealth::SECTION ];
		$this->assertSame( 'Performant Activity Log', $ours['label'] );
		$this->assertArrayNotHasKey( 'private', $ours );

		$block = array();
		foreach ( explode( "\n", Diagnostics::text() ) as $line ) {
			if ( '' !== $line && 0 !== strpos( $line, '### ' ) ) {
				$block[] = $line;
			}
		}
		$fields = array();
		foreach ( $ours['fields'] as $key => $field ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', $key );
			$this->assertSame( array( 'label', 'value' ), array_keys( $field ) );
			$fields[] = $field['label'] . ': ' . $field['value'];
		}
		$this->assertSame( $block, $fields );
		$this->assertContains( 'Table: exists', $fields );
		$this->assertSame( 'Last prune', $ours['fields']['last_prune']['label'] );
		$this->assertSame( 'not yet', $ours['fields']['last_prune']['value'] );
		$this->assertContains( 'Last prune: not yet', $block );
		$this->assertContains( 'System event: 2026-12-01 10:00:00 UTC, 3 more events in this request were not recorded.', $fields );
	}

	public function test_the_settings_are_fields_with_snake_case_keys() {
		Settings::update( array( 'ignored_options' => "one_name\ntwo_name" ) );

		$fields = ( new SiteHealth() )->add_section( array() )[ SiteHealth::SECTION ]['fields'];

		$expected = array(
			'keep_events_for'                       => array( 'Keep events for', '60 days (default)' ),
			'keep_at_most'                          => array( 'Keep at most', '10000 events (default)' ),
			'show_recent_activity_on_the_dashboard' => array( 'Show recent activity on the Dashboard', 'no (default)' ),
			'ip_addresses'                          => array( 'IP addresses', 'stored in full (default)' ),
			'ignored_settings'                      => array( 'Ignored settings', '2 names' ),
		);
		foreach ( $expected as $key => [ $label, $value ] ) {
			$this->assertSame( $label, $fields[ $key ]['label'] ?? null, $key );
			$this->assertSame( $value, $fields[ $key ]['value'] ?? null, $key );
		}
	}

	public function test_a_repeated_fact_gets_a_numbered_key() {
		Store::insert_many(
			array(
				$this->event(
					array(
						'ts'      => '2026-12-02 09:00:00',
						'type'    => 'system',
						'action'  => 'overflow',
						'summary' => '5 more events in this request were not recorded.',
					)
				),
			)
		);

		$fields = ( new SiteHealth() )->add_section( array() )[ SiteHealth::SECTION ]['fields'];

		$this->assertSame( 'Object cache drop-in', $fields['object_cache_drop_in']['label'] );
		$this->assertSame( '2026-12-02 09:00:00 UTC, 5 more events in this request were not recorded.', $fields['system_event']['value'] );
		$this->assertSame( '2026-12-01 10:00:00 UTC, 3 more events in this request were not recorded.', $fields['system_event_2']['value'] );
		$this->assertSame( 'System event', $fields['system_event_2']['label'] );
	}

	public function test_the_section_holds_nothing_personal() {
		$user = self::factory()->user->create( array( 'user_login' => 'health_login' ) );
		wp_set_current_user( $user );

		$text = '';
		foreach ( ( new SiteHealth() )->add_section( array() )[ SiteHealth::SECTION ]['fields'] as $key => $field ) {
			$text .= "{$key} {$field['label']}: {$field['value']}\n";
		}

		$this->assertStringNotContainsString( '@', $text );
		$this->assertDoesNotMatchRegularExpression( '/\b\d{1,3}(\.\d{1,3}){3}\b/', $text );
		$this->assertStringNotContainsString( 'health_person', $text );
		$this->assertStringNotContainsString( 'health_login', $text );
		$this->assertStringNotContainsString( 'elsewhere', $text );
		$home = wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#[a-z]+://[^\s,]*#i', $text, $urls );
		$this->assertSame( array( $home ), array_values( array_unique( $urls[0] ) ) );
	}

	public function test_a_missing_table_says_so_and_is_not_queried() {
		$this->drop_table();
		$queries = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return $query;
			}
		);

		$fields = ( new SiteHealth() )->add_section( array() )[ SiteHealth::SECTION ]['fields'];

		$this->assertSame( 'missing', $fields['table']['value'] );
		$this->assertArrayNotHasKey( 'rows', $fields );
		$this->assertStringStartsWith( 'the log table is missing', $fields['problem']['value'] );
		foreach ( $queries as $query ) {
			if ( 0 !== stripos( $query, 'SHOW TABLES' ) ) {
				$this->assertStringNotContainsString( Store::table(), $query );
			}
		}
	}

	/**
	 * Boot the plugin again, as on an admin request.
	 */
	private function boot_in_admin(): void {
		set_current_screen( 'dashboard' );
		$this->set_booted( false );
		Plugin::boot();
	}

	/**
	 * Set Plugin's once-only flag.
	 *
	 * @param bool $booted Value.
	 */
	private function set_booted( bool $booted ): void {
		$flag = perflog_accessible( new ReflectionProperty( Plugin::class, 'booted' ) );
		if ( PHP_VERSION_ID < 80100 ) {
			// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
			$flag->setAccessible( true );
		}
		$flag->setValue( null, $booted );
	}

	/**
	 * Whether a SiteHealth callback is on `debug_information`.
	 */
	private function is_hooked(): bool {
		foreach ( $GLOBALS['wp_filter']['debug_information']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof SiteHealth ) {
					return true;
				}
			}
		}
		return false;
	}
}
