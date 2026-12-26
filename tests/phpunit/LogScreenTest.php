<?php
/**
 * The log screen: rendering, escaping, filters, the missing table, the query budget and where
 * our assets load.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogFilters;
use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\WriteErrorNotice;
use Performant\ActivityLog\Listeners\Content;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\LogScreen, Admin\LogFilters and Admin\LogTable.
 */
class LogScreenTest extends StoreTestCase {

	/**
	 * The screen under test.
	 *
	 * @var LogScreen
	 */
	private LogScreen $screen;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->screen = new LogScreen();
		$_GET         = array( 'page' => LogScreen::SLUG );
	}

	public function tear_down() {
		$_GET = array();
		wp_dequeue_style( LogScreen::HANDLE );
		wp_dequeue_script( LogScreen::HANDLE );
		parent::tear_down();
	}

	/**
	 * The sentence our errors end with: "Copy diagnostics" links to the Support tab (`&` in any entity form).
	 * Built from admin_url(), as the test site's address is the environment's, not ours.
	 */
	private static function help_link(): string {
		$tools = preg_quote( admin_url( 'tools.php?page=perflog' ), '#' );
		return '#Need help\? <a href="' . $tools . '&(?:\#0?38|amp);tab=support">Copy diagnostics</a> and paste them into a support request\.#';
	}

	/**
	 * The screen's HTML.
	 */
	private function render(): string {
		ob_start();
		$this->screen->render();
		return (string) ob_get_clean();
	}

	public function test_lists_events_newest_first_with_local_time_and_utc_datetime(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		Store::insert_many(
			array(
				$this->event( self::timed( 'Older one', '2026-12-01 10:00:00' ) ),
				$this->event( self::timed( 'Newer one', '2026-12-02 10:00:00' ) ),
			)
		);

		$html = $this->render();

		$this->assertLessThan( strpos( $html, 'Older one' ), strpos( $html, 'Newer one' ) );
		$this->assertStringContainsString( '<time datetime="2026-12-02T10:00:00Z">', $html );
		$this->assertStringContainsString( '11:00', $html, 'Paris is UTC+1 in December.' );
	}

	public function test_the_role_filter_shows_only_that_roles_users_and_says_who_is_not_matched(): void {
		$admin_a = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$admin_b = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		Store::insert_many(
			array(
				$this->event( self::timed( 'By admin A', '2026-12-01 10:00:00' ) + array( 'user_id' => $admin_a ) ),
				$this->event( self::timed( 'By admin B', '2026-12-01 11:00:00' ) + array( 'user_id' => $admin_b ) ),
				$this->event( self::timed( 'By editor', '2026-12-01 12:00:00' ) + array( 'user_id' => $editor ) ),
			)
		);
		$_GET['role'] = 'administrator';

		$html = $this->render();

		$this->assertStringContainsString( 'By admin A', $html );
		$this->assertStringContainsString( 'By admin B', $html );
		$this->assertStringNotContainsString( 'By editor', $html );
		$this->assertStringContainsString( 'Users who have since been deleted or changed role are not matched.', $html );
		$this->assertStringContainsString( '<option value="administrator" selected', $html );
	}

	public function test_an_unknown_role_or_a_bad_ip_is_ignored(): void {
		Store::insert_many( array( $this->event( self::timed( 'One', '2026-12-01 10:00:00' ) ), $this->event( self::timed( 'Two', '2026-12-01 11:00:00' ) ) ) );
		$_GET['role'] = 'nonsense';
		$_GET['ip']   = 'not-an-ip';

		$html = $this->render();

		$this->assertStringContainsString( 'One', $html );
		$this->assertStringContainsString( 'Two', $html );
		$this->assertStringNotContainsString( 'have since been deleted', $html );
	}

	public function test_the_ip_filter_matches_the_stored_address_exactly(): void {
		Store::insert_many(
			array(
				$this->event( self::timed( 'From here', '2026-12-01 10:00:00' ) + array( 'ip' => '203.0.113.5' ) ),
				$this->event( self::timed( 'From there', '2026-12-01 11:00:00' ) + array( 'ip' => '198.51.100.7' ) ),
			)
		);
		$_GET['ip'] = '203.0.113.5';

		$html = $this->render();

		$this->assertStringContainsString( 'From here', $html );
		$this->assertStringNotContainsString( 'From there', $html );
	}

	public function test_similar_events_links_carry_type_action_and_object_or_only_type_and_action(): void {
		Store::insert_many(
			array(
				$this->event( self::timed( 'With object', '2026-12-01 10:00:00' ) ),
				$this->event( self::timed( 'No object', '2026-12-01 11:00:00' ) + self::no_object( 'auth', 'login' ) ),
			)
		);

		$html = html_entity_decode( $this->render() );

		$this->assertStringContainsString( 'type=post&event_action=updated&object_type=post&object_id=42">Similar events', $html );
		$this->assertStringContainsString( 'type=auth&event_action=login">Similar events', $html );
	}

	public function test_following_similar_events_shows_the_matching_rows_only(): void {
		Store::insert_many(
			array(
				$this->event( self::timed( 'Same one', '2026-12-01 10:00:00' ) ),
				$this->event( self::timed( 'Same two', '2026-12-01 11:00:00' ) ),
				$this->event( self::timed( 'Other action', '2026-12-01 12:00:00' ) + array( 'action' => 'deleted' ) ),
			)
		);
		$_GET = array(
			'page'         => LogScreen::SLUG,
			'type'         => 'post',
			'event_action' => 'updated',
			'object_type'  => 'post',
			'object_id'    => '42',
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Same one', $html );
		$this->assertStringContainsString( 'Same two', $html );
		$this->assertStringNotContainsString( 'Other action', $html );
	}

	public function test_similar_events_links_add_no_query(): void {
		Store::insert_many( array( $this->event( self::timed( 'One', '2026-12-01 10:00:00' ) ) ) );
		list( $base ) = $this->count_queries();

		Store::insert_many( array( $this->event( self::timed( 'Two', '2026-12-01 11:00:00' ) ), $this->event( self::timed( 'Three', '2026-12-01 12:00:00' ) ) ) );
		list( $more ) = $this->count_queries();

		$this->assertSame( $base, $more );
	}

	public function test_every_cell_of_an_event_row_carries_its_column_heading(): void {
		Store::insert_many( array( $this->event( self::timed( 'One', '2026-12-01 10:00:00' ) ) ) );

		$html = $this->render();

		foreach ( array( 'When', 'Who', 'What', 'Type', 'IP address' ) as $heading ) {
			$this->assertStringContainsString( 'data-colname="' . $heading . '"', $html );
		}
		preg_match( '#<tr class="perflog-event">(.*?)</tr>#s', $html, $m );
		$this->assertSame( 5, preg_match_all( '#<td class="column-\w+" data-colname="[^"]+"#', $m[1] ) );
	}

	public function test_summary_and_data_holding_script_are_escaped(): void {
		Store::insert_many(
			array(
				$this->event(
					array(
						'summary' => '<script>alert(1)</script>',
						'data'    => array(
							'<b>name</b>' => '<script>alert(2)</script>',
							'nested'      => array( '<img src=x onerror=alert(3)>' ),
						),
					)
				),
			)
		);

		$html = $this->render();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<b>name', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(2)&lt;/script&gt;', $html );
	}

	public function test_details_row_has_a_button_the_data_browser_and_object(): void {
		Store::insert_many( array( $this->event( array( 'data' => array( 'option' => 'blogname' ) ) ) ) );

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<button type="button" class="button-link perflog-toggle" aria-expanded="false" aria-controls="perflog-details-\d+">/', $html );
		$this->assertStringContainsString( '<dt>option</dt><dd>blogname</dd>', $html );
		$this->assertStringContainsString( 'Firefox on Linux', $html );
		$this->assertStringContainsString( 'object_type=post&#038;object_id=42', $html );
		$this->assertStringContainsString( 'Show everything for this item', $html );
	}

	public function test_a_setting_row_has_a_history_link_and_a_content_row_does_not(): void {
		Store::insert_many(
			array(
				$this->event(
					array(
						'type'        => 'setting',
						'object_type' => 'option',
						'object_id'   => 'blogname',
						'data'        => array(
							'old' => 'a',
							'new' => 'b',
						),
					)
				),
			)
		);
		$this->assertStringContainsString( 'history=blogname', $this->render() );
		$this->assertStringContainsString( '>History</a>', $this->render() );
	}

	public function test_a_content_row_has_no_history_link(): void {
		Store::insert_many( array( $this->event( array( 'type' => 'content' ) ) ) );
		$this->assertStringNotContainsString( '>History</a>', $this->render() );
	}

	public function test_details_link_to_the_edited_post_but_not_a_deleted_one(): void {
		$edited  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$deleted = $edited + 1000;
		Store::insert_many(
			array(
				$this->event( self::object( 'edited', (string) $edited, 'Edited the page' ) ),
				$this->event( self::object( 'deleted', (string) $deleted, 'Deleted a page' ) ),
			)
		);

		$html = $this->render();
		$edit = esc_url( admin_url( 'post.php?post=' . $edited . '&action=edit' ) );

		$this->assertSame( 1, substr_count( $html, 'Open this item' ) );
		$this->assertStringContainsString( '<p><a href="' . $edit . '">Open this item</a> ', $html );
		$this->assertStringNotContainsString( 'post=' . $deleted . '&#038;action=edit', $html );
		$this->assertSame( 2, substr_count( $html, 'Show everything for this item' ) );
		$this->assertStringContainsString( 'object_type=post&#038;object_id=' . $deleted, $html );
		$this->assertStringContainsString( 'object_type=post&#038;object_id=' . $edited, $html );
	}

	public function test_object_links_add_no_query(): void {
		$types = array( 'post', 'attachment', 'product', 'comment', 'user', 'plugin', 'theme', 'core', 'site', 'option' );
		$mixed = array();
		$plain = array();
		for ( $i = 0; $i < LogScreen::PER_PAGE; $i++ ) {
			$columns = array(
				'object_type' => $types[ $i % count( $types ) ],
				'object_id'   => (string) ( $i + 1 ),
				'summary'     => 'Event ' . $i,
			);
			$mixed[] = $this->event( array_merge( $columns, array( 'type' => 'content' ) ) );
			$plain[] = $this->event(
				array_merge(
					$columns,
					array(
						'type'        => 'setting',
						'object_type' => 'option',
					)
				)
			);
		}
		Store::insert_many( array_merge( $plain, $mixed ) );

		$_GET['type']           = 'setting';
		list( $without, $html ) = $this->count_queries();
		$this->assertSame( LogScreen::PER_PAGE, substr_count( $html, 'class="perflog-event"' ) );
		$this->assertStringNotContainsString( 'Open this item', $html );

		$_GET['type']        = 'content';
		list( $with, $html ) = $this->count_queries();
		$this->assertSame( 45, substr_count( $html, 'Open this item' ), 'Every type but option links.' );

		$this->assertSame( $without, $with );
	}

	public function test_empty_states(): void {
		$this->assertStringContainsString( 'Nothing logged yet. Events appear here as people change things on your site.', $this->render() );

		Store::insert_many( array( $this->event() ) );
		$_GET['s'] = 'no such thing';
		$html      = $this->render();
		$this->assertStringContainsString( 'No events match these filters.', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
	}

	public function test_clear_filters_shows_only_when_a_filter_is_set(): void {
		Store::insert_many( array( $this->event() ) );
		$this->assertStringNotContainsString( 'Clear filters', $this->render() );
	}

	public function test_filters_become_query_args_with_local_dates_in_utc(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		$filters = new LogFilters(
			array(
				's'       => ' hello ',
				'user_id' => '0',
				'type'    => 'plugin',
				'from'    => '2026-12-01',
				'to'      => '2026-12-02',
				'paged'   => '3',
			)
		);

		$args = $filters->query_args();

		$this->assertSame( 'hello', $args['search'] );
		$this->assertSame( 0, $args['user_id'] );
		$this->assertSame( 'plugin', $args['type'] );
		$this->assertSame( '2026-11-30 23:00:00', $args['since'] );
		$this->assertSame( '2026-12-02 22:59:59', $args['until'] );
		$this->assertSame( 3, $args['page'] );
		$this->assertSame( LogScreen::PER_PAGE, $args['per_page'] );
		$this->assertTrue( $filters->is_filtered() );
	}

	public function test_invalid_filter_values_are_ignored(): void {
		$request = array(
			'user_id' => 'x',
			'type'    => 'Bad Type!',
			'from'    => '2026-13-45',
			'to'      => 'today',
		);
		$args    = ( new LogFilters( $request ) )->query_args();

		$this->assertArrayNotHasKey( 'user_id', $args );
		$this->assertArrayNotHasKey( 'type', $args );
		$this->assertArrayNotHasKey( 'since', $args );
		$this->assertArrayNotHasKey( 'until', $args );
	}

	public function test_user_select_lists_each_user_once(): void {
		Store::insert_many(
			array(
				$this->event( self::by( 0, 'WP-CLI' ) ),
				$this->event( self::by( 0, 'Cron' ) ),
				$this->event( self::by( 7, 'editor_jo' ) ),
				$this->event( self::by( 7, 'editor_jo' ) ),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( '<option value="0">Cron, WP-CLI</option>', $html );
		$this->assertSame( 1, substr_count( $html, '<option value="7">editor_jo</option>' ) );
	}

	public function test_missing_table_shows_the_repair_notice(): void {
		$this->drop_table();

		$html = $this->render();

		$this->assertStringContainsString( 'The log table is missing. Repair creates it again; your settings are kept.', $html );
		$this->assertStringContainsString( 'name="action" value="perflog_repair"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_repair_recreates_the_table_and_redirects_to_the_screen(): void {
		$this->drop_table();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_repair' );
		$redirect             = array();
		$stop                 = static function ( $location, $status ) use ( &$redirect ) {
			$redirect = array( $location, $status );
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );

		try {
			$this->without_temporary_tables( array( $this->screen, 'repair' ) );
			$this->fail( 'repair() should redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop, 10 );
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertTrue( Store::exists() );
		$this->assertStringContainsString( 'page=perflog', $redirect[0] );
		$this->assertStringContainsString( 'perflog_repaired=1', $redirect[0] );
		$this->assertSame( 302, $redirect[1] );
	}

	public function test_a_failed_repair_says_what_the_database_said(): void {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_repair' );
		$died                 = null;
		$stop                 = static function () {
			throw new \RuntimeException( 'redirected instead of saying why' );
		};
		add_filter( 'wp_redirect', $stop );

		try {
			$this->with_create_table_failing( array( $this->screen, 'repair' ) );
		} catch ( \WPDieException $e ) {
			$died = $e;
		} finally {
			remove_filter( 'wp_redirect', $stop );
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertInstanceOf( \WPDieException::class, $died );
		$this->assertSame( 500, $died->getCode() );
		$this->assertStringContainsString( 'The log table could not be created. The database said: ', $died->getMessage() );
		$this->assertStringContainsString( 'SQL syntax', $died->getMessage() );
		$this->assertStringContainsString( 'can create tables, then go back and press Repair.', $died->getMessage() );
		$this->assertMatchesRegularExpression( self::help_link(), $died->getMessage() );
		$this->assertFalse( Store::exists() );
	}

	public function test_a_failed_repair_escapes_the_database_reason(): void {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_repair' );
		$died                 = null;
		$inject               = static function ( $sql ) {
			return str_replace( '(broken', '(broken<script>alert(1)</script>', (string) $sql );
		};
		add_filter( 'query', $inject, 20 );

		try {
			$this->with_create_table_failing( array( $this->screen, 'repair' ) );
		} catch ( \WPDieException $e ) {
			$died = $e;
		} finally {
			remove_filter( 'query', $inject, 20 );
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertInstanceOf( \WPDieException::class, $died );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $died->getMessage() );
		$this->assertStringNotContainsString( '<script>', $died->getMessage() );
	}

	public function test_repair_without_the_capability_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_repair' );

		try {
			$this->screen->repair();
			$this->fail( 'repair() should die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	public function test_a_failed_write_shows_its_count_time_and_reason_with_dismiss(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		update_option( Recorder::WRITE_ERROR_OPTION, self::write_error() );

		$html = $this->render();

		$this->assertStringContainsString( '3 events could not be saved, most recently on 2026-12-01 11:00. The database said: Data too long for column &#039;summary&#039; at row 1.', $html );
		$this->assertStringContainsString( 'name="action" value="perflog_dismiss_write_error"', $html );
		$this->assertStringContainsString( 'Dismiss', $html );
		$this->assertMatchesRegularExpression( self::help_link(), $html );
	}

	public function test_no_write_error_notice_without_a_failed_write(): void {
		$this->assertStringNotContainsString( 'could not be saved', $this->render() );
	}

	public function test_dismiss_deletes_the_write_error_and_redirects_to_the_screen(): void {
		update_option( Recorder::WRITE_ERROR_OPTION, self::write_error() );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_dismiss_write_error' );
		$redirect             = array();
		$stop                 = static function ( $location, $status ) use ( &$redirect ) {
			$redirect = array( $location, $status );
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );

		try {
			WriteErrorNotice::dismiss();
			$this->fail( 'WriteErrorNotice::dismiss() should redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop, 10 );
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertFalse( get_option( Recorder::WRITE_ERROR_OPTION ) );
		$this->assertStringContainsString( 'page=perflog', $redirect[0] );
		$this->assertSame( 302, $redirect[1] );
	}

	public function test_dismiss_without_the_capability_is_forbidden(): void {
		update_option( Recorder::WRITE_ERROR_OPTION, self::write_error() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perflog_dismiss_write_error' );

		$this->assert_dismiss_refused();
	}

	public function test_dismiss_with_a_bad_nonce_is_refused(): void {
		update_option( Recorder::WRITE_ERROR_OPTION, self::write_error() );
		$_REQUEST['_wpnonce'] = 'not-a-nonce';

		$this->assert_dismiss_refused();
	}

	/**
	 * Dismiss dies with 403 and keeps the write error.
	 */
	private function assert_dismiss_refused(): void {
		try {
			WriteErrorNotice::dismiss();
			$this->fail( 'WriteErrorNotice::dismiss() should die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}
		$this->assertIsArray( get_option( Recorder::WRITE_ERROR_OPTION ) );
	}

	/**
	 * A stored write error: three events lost, the last at 10:00 UTC on 2026-12-01.
	 *
	 * @return array<string, int|string>
	 */
	private static function write_error(): array {
		return array(
			'ts'      => '2026-12-01 10:00:00',
			'dropped' => 3,
			'message' => "Data too long for column 'summary' at row 1",
		);
	}

	public function test_no_notice_on_other_screens(): void {
		// After the drop: DROP TABLE commits the test's transaction, so a write before it would stay for later tests.
		$this->drop_table();
		update_option( Recorder::WRITE_ERROR_OPTION, self::write_error() );
		// Only our notices: other plugins' (WooCommerce's) expect a real admin screen.
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		$this->screen->hook();

		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as the admin does.
		do_action( 'all_admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as the admin does.
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_without_the_capability_nothing_renders(): void {
		Store::insert_many( array( $this->event() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->render() );
	}

	public function test_capability_is_filterable(): void {
		add_filter( 'perflog_view_capability', static fn() => 'edit_posts' );
		$this->assertSame( 'edit_posts', LogScreen::capability() );
		remove_all_filters( 'perflog_view_capability' );
		$this->assertSame( 'manage_options', LogScreen::capability() );
	}

	public function test_assets_load_on_our_screen_only(): void {
		set_current_screen( 'tools' );
		$this->screen->add_menu();

		$this->screen->enqueue( 'index.php' );
		$this->screen->enqueue( 'tools.php' );
		$this->assertFalse( wp_style_is( LogScreen::HANDLE ) );
		$this->assertFalse( wp_script_is( LogScreen::HANDLE ) );

		$this->screen->enqueue( get_plugin_page_hookname( LogScreen::SLUG, 'tools.php' ) );
		$this->assertTrue( wp_style_is( LogScreen::HANDLE ) );
		$this->assertTrue( wp_script_is( LogScreen::HANDLE ) );
	}

	public function test_admin_bar_has_no_item_of_ours(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$this->screen->hook();
		$bar = new \WP_Admin_Bar();
		do_action_ref_array( 'admin_bar_menu', array( &$bar ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as the admin does.

		foreach ( array_keys( (array) $bar->get_nodes() ) as $id ) {
			$this->assertStringNotContainsString( 'perflog', (string) $id );
		}
		$this->assertFalse( has_action( 'admin_bar_menu', array( $this->screen, 'add_menu' ) ) );
	}

	public function test_ten_thousand_rows_render_within_budget(): void {
		$this->seed( 10000 );
		$_GET['paged'] = '3';

		global $wpdb;
		$ours  = 0;
		$count = static function ( $sql ) use ( &$ours ) {
			// "perflog", not the table name: SHOW TABLES LIKE escapes its underscores.
			$ours += str_contains( (string) $sql, 'perflog' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		$start = microtime( true );
		$html  = $this->render();
		$ms    = ( microtime( true ) - $start ) * 1000;
		remove_filter( 'query', $count );

		fwrite( STDERR, sprintf( "\nLog screen, 10,000 rows: %.1f ms, %d queries on the table.\n", $ms, $ours ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertLessThanOrEqual( 5, $ours );
		$this->assertLessThan( 300, $ms );
		$this->assertSame( LogScreen::PER_PAGE, substr_count( $html, 'class="perflog-event"' ) );
		$this->assertSame( LogScreen::PER_PAGE, 2 * substr_count( $html, '<caption class=\'diff-title\'>Title</caption>' ), 'Half the events show their diff.' );
		$this->assertStringContainsString( '10,000 events', $html );
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Columns for an event with this summary and time.
	 *
	 * @param string $summary Summary.
	 * @param string $ts      UTC time.
	 * @return array<string, string>
	 */
	private static function timed( string $summary, string $ts ): array {
		return array(
			'summary' => $summary,
			'ts'      => $ts,
		);
	}

	/**
	 * Columns for a content event on this post.
	 *
	 * @param string $action  Action.
	 * @param string $id      Post ID.
	 * @param string $summary Summary.
	 * @return array<string, string>
	 */
	private static function object( string $action, string $id, string $summary ): array {
		return array(
			'type'        => 'content',
			'action'      => $action,
			'object_type' => 'post',
			'object_id'   => $id,
			'summary'     => $summary,
		);
	}

	/**
	 * Render the screen once warm, then again counting its queries.
	 *
	 * @return array{0: int, 1: string} The queries the second render ran, and its HTML.
	 */
	private function count_queries(): array {
		global $wpdb;
		$this->render();
		$before = $wpdb->num_queries;
		$html   = $this->render();
		return array( $wpdb->num_queries - $before, $html );
	}

	/**
	 * Columns for an event without an object.
	 *
	 * @param string $type   Type.
	 * @param string $action Action.
	 * @return array<string, string>
	 */
	private static function no_object( string $type, string $action ): array {
		return array(
			'type'        => $type,
			'action'      => $action,
			'object_type' => '',
			'object_id'   => '',
		);
	}

	/**
	 * Columns for an event by this user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $label   User label.
	 * @return array<string, int|string>
	 */
	private static function by( int $user_id, string $label ): array {
		return array(
			'user_id'    => $user_id,
			'user_label' => $label,
		);
	}

	/**
	 * A content edit's data: title and text changed, as Listeners\Content stores it.
	 *
	 * @param int $i Event number.
	 * @return array<string, mixed>
	 */
	private static function content_diff( int $i ): array {
		$text = "<!-- wp:paragraph -->\n<p>Paragraph %s of event $i, with a few words to compare.</p>\n<!-- /wp:paragraph -->\n";
		return array(
			'post_type' => 'page',
			'changed'   => array( 'post_title', 'post_content' ),
			'diff'      => array(
				'post_title'   => Content::pair( "Old title $i", "New title $i" ),
				'post_content' => Content::pair( str_repeat( sprintf( $text, 'before' ), 10 ), str_repeat( sprintf( $text, 'after' ), 10 ) ),
			),
		);
	}

	/**
	 * Write events in batches of 1,000, one minute apart; every other one is a content edit with a diff.
	 *
	 * @param int $count Events to write.
	 */
	private function seed( int $count ): void {
		$base = strtotime( '2026-01-01 00:00:00 UTC' );
		for ( $done = 0; $done < $count; $done += 1000 ) {
			$batch = array();
			$last  = min( $count, $done + 1000 );
			for ( $i = $done; $i < $last; $i++ ) {
				$batch[] = $this->event(
					array(
						'ts'      => gmdate( 'Y-m-d H:i:s', $base + 60 * $i ),
						'user_id' => $i % 5,
						'type'    => 0 === $i % 3 ? 'plugin' : 'content',
						'summary' => 'Event ' . $i,
						'data'    => 0 === $i % 2 ? self::content_diff( $i ) : array( 'option' => 'blogname' ),
					)
				);
			}
			Store::insert_many( $batch );
		}
	}

	/**
	 * The screen with one setting row.
	 *
	 * @param array<string, mixed> $data   Row data.
	 * @param string               $action Row action.
	 */
	private function render_setting( array $data, string $action = 'updated' ): string {
		Store::insert_many(
			array(
				$this->event(
					array(
						'type'        => 'setting',
						'action'      => $action,
						'object_type' => 'option',
						'object_id'   => 'blogname',
						'data'        => $data,
					)
				),
			)
		);
		return $this->render();
	}

	public function test_the_restore_button_shows_on_an_updated_setting_row_for_an_administrator(): void {
		$html = $this->render_setting(
			array(
				'old' => 'a',
				'new' => 'b',
			)
		);

		$this->assertStringContainsString( 'Restore the earlier value', $html );
		$this->assertStringContainsString( 'restore=', $html );
	}

	public function test_no_restore_button_on_an_added_row_a_masked_row_or_for_an_editor(): void {
		$html = $this->render_setting( array( 'new' => 'b' ), 'added' );
		$this->assertStringNotContainsString( 'Restore the earlier value', $html );
		$this->drop_rows();

		$html = $this->render_setting(
			array(
				'old' => '[masked]',
				'new' => '[masked]',
			)
		);
		$this->assertStringNotContainsString( 'Restore the earlier value', $html );
		$this->drop_rows();

		$data = array(
			'old' => 'a',
			'new' => 'b',
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$allow = static fn() => 'edit_posts';
		add_filter( 'perflog_view_capability', $allow );
		$html  = $this->render_setting( $data );
		remove_filter( 'perflog_view_capability', $allow );
		$this->assertStringNotContainsString( 'Restore the earlier value', $html );
	}

	/**
	 * Empty the log.
	 */
	private function drop_rows(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- A test emptying our own table.
		$wpdb->query( 'DELETE FROM ' . Store::table() );
	}
}
