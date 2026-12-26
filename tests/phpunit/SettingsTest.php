<?php
/**
 * Settings and the Settings tab (#30): defaults, validation, saving, permissions and multisite.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\SettingsScreen;
use Performant\ActivityLog\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings and Admin\SettingsScreen.
 */
class SettingsTest extends WP_UnitTestCase {

	/**
	 * The screen under test.
	 *
	 * @var SettingsScreen
	 */
	private SettingsScreen $screen;

	public function set_up() {
		parent::set_up();
		$this->screen = new SettingsScreen();
		$admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with no settings notices.
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		delete_option( Settings::OPTION );
		delete_site_option( Settings::OPTION );
		delete_transient( 'settings_errors' );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with no settings notices.
		parent::tear_down();
	}

	public function test_defaults_with_no_option(): void {
		$this->assertSame( 60, Settings::get( 'retention_days' ) );
		$this->assertSame( 10000, Settings::get( 'max_rows' ) );
		$this->assertFalse( get_option( Settings::OPTION ), 'Reading writes nothing.' );
	}

	public function test_a_broken_option_reads_as_the_defaults(): void {
		$this->store( 'not an array' );
		$this->assertSame( Settings::DEFAULTS, Settings::all() );

		$this->store(
			array(
				'retention_days' => 'soon',
				'max_rows'       => 5,
			)
		);
		$this->assertSame( Settings::DEFAULTS, Settings::all() );
	}

	public function test_valid_values_are_saved_and_autoloaded_on_a_single_site(): void {
		$errors = Settings::update(
			array(
				'retention_days' => ' 30 ',
				'max_rows'       => '250000',
			)
		);

		$this->assertSame( array(), $errors );
		$this->assertSame( 30, Settings::get( 'retention_days' ) );
		$this->assertSame( 250000, Settings::get( 'max_rows' ) );
		if ( ! is_multisite() ) {
			$this->assertArrayHasKey( Settings::OPTION, wp_load_alloptions(), 'Autoloaded, so reading it costs no query.' );
		}
	}

	public function test_out_of_range_or_non_numeric_values_keep_the_old_value_and_report_an_error(): void {
		Settings::update(
			array(
				'retention_days' => '90',
				'max_rows'       => '20000',
			)
		);

		foreach ( array( '0', '3651', 'abc', '12.5', '-3', '' ) as $bad ) {
			$errors = Settings::update(
				array(
					'retention_days' => $bad,
					'max_rows'       => '5000',
				)
			);
			$this->assertSame( array( 'retention_days' ), array_keys( $errors ), "'{$bad}' is not accepted." );
			$this->assertSame( 90, Settings::get( 'retention_days' ) );
		}
		$this->assertSame( 5000, Settings::get( 'max_rows' ), 'A valid field is still saved.' );

		$errors = Settings::update( array( 'max_rows' => '999' ) );
		$this->assertSame( array( 'max_rows' ), array_keys( $errors ) );
		$this->assertSame( 5000, Settings::get( 'max_rows' ) );
		$this->assertSame( 90, Settings::get( 'retention_days' ), 'A missing field keeps its value.' );
	}

	public function test_bounds_are_inclusive(): void {
		$this->assertSame(
			array(),
			Settings::update(
				array(
					'retention_days' => '3650',
					'max_rows'       => '1000000',
				)
			)
		);
		$this->assertSame(
			array(),
			Settings::update(
				array(
					'retention_days' => '1',
					'max_rows'       => '1000',
				)
			)
		);
		$this->assertSame(
			array(
				'retention_days'   => 1,
				'max_rows'         => 1000,
				'dashboard_widget' => 0,
				'ignored_options'  => array(),
				'recorded_options' => array(),
				'ip_addresses'     => 0,
				'weekly_summary'   => 0,
				'summary_email'    => '',
				'keep_log'         => 0,
			),
			Settings::all()
		);
	}

	public function test_ignored_options_are_saved_one_per_line_and_bad_lines_are_dropped_with_an_error(): void {
		$this->assertSame( array(), Settings::ignored_options(), 'Empty by default.' );

		$errors = Settings::update(
			array( 'ignored_options' => "my_cache_*\r\n  spaced.name-2  \n\nBad Name\nno/slash\n" . str_repeat( 'a', 192 ) . "\n" . str_repeat( 'b', 191 ) . "\nmy_cache_*" )
		);

		$this->assertSame( array( 'my_cache_*', 'spaced.name-2', str_repeat( 'b', 191 ) ), Settings::ignored_options() );
		$this->assertSame( array( 'ignored_options' ), array_keys( $errors ) );
		$this->assertStringContainsString( '3 lines were not saved', $errors['ignored_options'] );

		$this->assertSame( array(), Settings::update( array( 'ignored_options' => '' ) ), 'An empty field is valid.' );
		$this->assertSame( array(), Settings::ignored_options() );
	}

	public function test_ignored_options_keep_the_first_200_lines(): void {
		$lines  = array_map( static fn( $i ) => "option_{$i}", range( 1, 201 ) );
		$errors = Settings::update( array( 'ignored_options' => implode( "\n", $lines ) ) );

		$this->assertSame( array_slice( $lines, 0, 200 ), Settings::ignored_options() );
		$this->assertStringContainsString( 'first 200', $errors['ignored_options'] );
	}

	public function test_recorded_options_default_to_empty_and_then_every_name_is_recorded(): void {
		$this->assertSame( array(), Settings::DEFAULTS['recorded_options'] );
		$this->assertSame( array(), Settings::recorded_options() );
		$this->assertTrue( Settings::records_option( 'siteurl' ) );
	}

	public function test_recorded_options_narrow_to_matching_names(): void {
		$this->assertSame( array(), Settings::update( array( 'recorded_options' => "blogname\nwoocommerce_*" ) ) );

		$this->assertSame( array( 'blogname', 'woocommerce_*' ), Settings::recorded_options() );
		$this->assertTrue( Settings::records_option( 'blogname' ) );
		$this->assertTrue( Settings::records_option( 'woocommerce_currency' ) );
		$this->assertFalse( Settings::records_option( 'siteurl' ) );
	}

	public function test_recorded_options_drop_bad_lines_and_keep_200_with_the_same_errors(): void {
		$errors = Settings::update( array( 'recorded_options' => "good_name\nBad Name\nno/slash" ) );
		$this->assertSame( array( 'good_name' ), Settings::recorded_options() );
		$this->assertSame( array( 'recorded_options' ), array_keys( $errors ) );
		$this->assertStringContainsString( '2 lines were not saved', $errors['recorded_options'] );

		$lines  = array_map( static fn( $i ) => "option_{$i}", range( 1, 201 ) );
		$errors = Settings::update( array( 'recorded_options' => implode( "\n", $lines ) ) );
		$this->assertSame( array_slice( $lines, 0, 200 ), Settings::recorded_options() );
		$this->assertStringContainsString( 'first 200', $errors['recorded_options'] );
	}

	public function test_a_broken_stored_recorded_list_reads_as_its_valid_names_or_the_default(): void {
		$this->store( array( 'recorded_options' => array( 'good_*', 'Bad Name', 7 ) ) );
		$this->assertSame( array( 'good_*' ), Settings::recorded_options() );

		$this->store( array( 'recorded_options' => 'not a list' ) );
		$this->assertSame( array(), Settings::recorded_options() );
	}

	public function test_a_broken_stored_list_reads_as_its_valid_names(): void {
		$this->store( array( 'ignored_options' => array( 'good_*', 'Bad Name', 7, array( 'x' ) ) ) );
		$this->assertSame( array( 'good_*' ), Settings::ignored_options() );

		$this->store( array( 'ignored_options' => 'not a list' ) );
		$this->assertSame( array(), Settings::ignored_options() );
	}

	public function test_ignores_option_matches_whole_names_with_star_as_any_run(): void {
		Settings::update( array( 'ignored_options' => "my_cache_*\n*_tmp\na.b" ) );

		foreach ( array( 'my_cache_', 'my_cache_x.y', 'x_tmp', '_tmp', 'a.b' ) as $name ) {
			$this->assertTrue( Settings::ignores_option( $name ), $name );
		}
		foreach ( array( 'my_cachex', 'x_my_cache_y', 'x_tmp_', 'axb', 'a.bc' ) as $name ) {
			$this->assertFalse( Settings::ignores_option( $name ), $name );
		}
	}

	public function test_the_tab_shows_the_ignored_settings_field_and_the_built_in_rule(): void {
		Settings::update( array( 'ignored_options' => "my_cache_*\nother_option" ) );
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => 'settings',
		);

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<textarea[^>]*name="ignored_options"[^>]*>my_cache_\*\nother_option<\/textarea>/', $html );
		$this->assertStringContainsString( 'Always ignored', $html );
		foreach ( array( 'cron', 'rewrite_rules', '_transient_*', 'perflog_*', 'action_scheduler_*', '*_lock', '*_last_run', '*_version' ) as $name ) {
			$this->assertStringContainsString( '<code>' . $name . '</code>', $html );
		}
	}

	public function test_save_posts_the_ignored_settings_and_reports_bad_lines_on_the_screen(): void {
		$_POST    = array( 'ignored_options' => "my_cache_*\nBad <b>Name</b>" );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );
		$this->redirect_after( array( $this->screen, 'save' ) );
		$_GET = array(
			'page'             => LogScreen::SLUG,
			'tab'              => 'settings',
			'settings-updated' => 'true',
		);

		$html = $this->render();

		$this->assertSame( array( 'my_cache_*' ), Settings::ignored_options() );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( '1 line was not saved', $html );
	}

	public function test_save_stores_the_values_and_redirects_with_the_success_notice(): void {
		$redirect = $this->save_as_posted( '30', '10000' );

		$this->assertSame( 30, Settings::get( 'retention_days' ) );
		$this->assertStringContainsString( 'page=perflog', $redirect );
		$this->assertStringContainsString( 'tab=settings', $redirect );
		$this->assertStringContainsString( 'settings-updated=true', $redirect );
		$this->assertSame( array( 'success' ), array_column( (array) get_transient( 'settings_errors' ), 'type' ) );
	}

	public function test_save_with_a_bad_value_reports_the_error_on_the_screen(): void {
		$this->save_as_posted( 'abc', '10000' );
		$_GET = array(
			'page'             => LogScreen::SLUG,
			'tab'              => 'settings',
			'settings-updated' => 'true',
		);

		$html = $this->render();

		$this->assertSame( 60, Settings::get( 'retention_days' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'whole number from 1 to 3,650', $html );
		$this->assertStringNotContainsString( 'Settings saved.', $html );
	}

	public function test_save_without_the_nonce_changes_nothing(): void {
		$_POST = array(
			'retention_days' => '30',
			'max_rows'       => '10000',
		);

		$this->assertSame( 403, $this->dies( array( $this->screen, 'save' ) ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_site_option( Settings::OPTION ) );
	}

	public function test_save_without_the_capability_changes_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST    = array(
			'retention_days' => '30',
			'max_rows'       => '10000',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );

		$this->assertSame( 403, $this->dies( array( $this->screen, 'save' ) ) );
		$this->assertSame( 60, Settings::get( 'retention_days' ) );
	}

	public function test_the_tab_shows_both_fields_with_their_values(): void {
		Settings::update(
			array(
				'retention_days' => '45',
				'max_rows'       => '20000',
			)
		);
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => 'settings',
		);

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<input[^>]*name="retention_days"[^>]*value="45"/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="max_rows"[^>]*value="20000"/', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'nav-tab nav-tab-active" href="' . esc_url( SettingsScreen::url() ) . '"', $html );
		$this->assertStringNotContainsString( 'notice', $html, 'No notice before a save.' );
	}

	public function test_keep_log_is_off_by_default_and_the_tab_shows_it_with_its_warning(): void {
		$this->assertSame( 0, Settings::get( 'keep_log' ) );
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => 'settings',
		);

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="perflog-keep-log" name="keep_log" value="1" aria-describedby="perflog-keep-log-help" \/> Keep the activity log when the plugin is deleted<\/label>/', $html );
		$this->assertStringContainsString( '<p class="description" id="perflog-keep-log-help">Off: deleting the plugin deletes the log and its settings. This can&#039;t be undone.</p>', $html );
	}

	public function test_save_turns_keep_log_on_and_off(): void {
		$_POST    = array( 'keep_log' => '1' );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );
		$this->redirect_after( array( $this->screen, 'save' ) );
		$this->assertSame( 1, Settings::get( 'keep_log' ) );

		$this->assertSame( array(), Settings::update( array( 'keep_log' => '0' ) ) );
		$this->assertSame( 0, Settings::get( 'keep_log' ) );
	}

	public function test_a_bad_keep_log_value_keeps_the_old_one_with_an_error(): void {
		Settings::update( array( 'keep_log' => '1' ) );

		$errors = Settings::update( array( 'keep_log' => '2' ) );

		$this->assertSame( 1, Settings::get( 'keep_log' ) );
		$this->assertStringContainsString( 'It stays on.', $errors['keep_log'] ?? '' );
	}

	public function test_the_weekly_summary_is_off_by_default_with_no_address(): void {
		$this->assertSame( 0, Settings::get( 'weekly_summary' ) );
		$this->assertSame( '', Settings::all()['summary_email'] );
	}

	public function test_the_weekly_summary_switch_and_a_valid_address_are_saved(): void {
		$errors = Settings::update(
			array(
				'weekly_summary' => '1',
				'summary_email'  => ' owner@example.org ',
			)
		);

		$this->assertSame( array(), $errors );
		$this->assertSame( 1, Settings::get( 'weekly_summary' ) );
		$this->assertSame( 'owner@example.org', Settings::all()['summary_email'] );
		$this->assertSame( 'owner@example.org', Settings::summary_address() );
	}

	public function test_an_empty_address_means_the_admin_email(): void {
		Settings::update( array( 'summary_email' => 'owner@example.org' ) );
		if ( is_multisite() ) {
			update_site_option( 'admin_email', 'network@example.org' );
			update_option( 'admin_email', 'site@example.org' );
		} else {
			update_option( 'admin_email', 'site@example.org' );
		}

		$this->assertSame( array(), Settings::update( array( 'summary_email' => '' ) ) );

		$this->assertSame( '', Settings::all()['summary_email'] );
		$this->assertSame( is_multisite() ? 'network@example.org' : 'site@example.org', Settings::summary_address() );
	}

	public function test_a_bad_address_keeps_the_saved_one_with_an_error(): void {
		Settings::update( array( 'summary_email' => 'owner@example.org' ) );

		$errors = Settings::update( array( 'summary_email' => 'not-an-email' ) );

		$this->assertSame( "Weekly summary address: enter one email address, or leave it empty to use the site's admin email. It stays as it was.", $errors['summary_email'] ?? '' );
		$this->assertSame( 'owner@example.org', Settings::all()['summary_email'] );

		$long   = str_repeat( 'a', 90 ) . '@example.org';
		$errors = Settings::update( array( 'summary_email' => $long ) );
		$this->assertArrayHasKey( 'summary_email', $errors, 'At most 100 characters.' );
		$this->assertSame( 'owner@example.org', Settings::all()['summary_email'] );
	}

	public function test_a_bad_weekly_summary_value_keeps_the_old_one_with_an_error(): void {
		$errors = Settings::update( array( 'weekly_summary' => '2' ) );
		$this->assertSame( 0, Settings::get( 'weekly_summary' ) );
		$this->assertSame( 'Email a weekly summary: the value was not understood. It stays off.', $errors['weekly_summary'] ?? '' );

		Settings::update( array( 'weekly_summary' => '1' ) );
		$errors = Settings::update( array( 'weekly_summary' => '2' ) );
		$this->assertSame( 1, Settings::get( 'weekly_summary' ) );
		$this->assertSame( 'Email a weekly summary: the value was not understood. It stays on.', $errors['weekly_summary'] ?? '' );
	}

	public function test_broken_stored_weekly_summary_values_read_as_the_defaults(): void {
		$this->store(
			array(
				'weekly_summary' => 'yes',
				'summary_email'  => 'not-an-email',
			)
		);
		$this->assertSame( 0, Settings::get( 'weekly_summary' ) );
		$this->assertSame( '', Settings::all()['summary_email'] );

		$this->store( array( 'summary_email' => array( 'owner@example.org' ) ) );
		$this->assertSame( '', Settings::all()['summary_email'] );
	}

	public function test_the_tab_shows_the_weekly_summary_row_and_saves_it(): void {
		update_option( 'admin_email', 'site@example.org' );
		if ( is_multisite() ) {
			update_site_option( 'admin_email', 'site@example.org' );
		}
		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => 'settings',
		);

		$html = $this->render();

		$this->assertStringContainsString( '<th scope="row">Weekly summary</th>', $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="perflog-weekly-summary" name="weekly_summary" value="1" \/> Email a weekly summary of the log<\/label>/', $html );
		$this->assertMatchesRegularExpression( '/<label for="perflog-summary-email">Send to<\/label>/', $html );
		$this->assertMatchesRegularExpression( '/<input type="email" class="regular-text" id="perflog-summary-email" name="summary_email" value="" placeholder="site@example.org" maxlength="100" aria-describedby="perflog-summary-email-help" \/>/', $html );
		$this->assertStringContainsString( 'A week with no events sends nothing. Empty: the site&#039;s admin email.', $html );
		$this->assertLessThan( strpos( $html, 'name="keep_log"' ), strpos( $html, 'name="summary_email"' ) );
		$this->assertGreaterThan( strpos( $html, 'name="ignored_options"' ), strpos( $html, 'name="weekly_summary"' ) );

		$_POST    = array(
			'weekly_summary' => '1',
			'summary_email'  => 'owner@example.org',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );
		$this->redirect_after( array( $this->screen, 'save' ) );
		$this->assertSame( 1, Settings::get( 'weekly_summary' ) );
		$this->assertSame( 'owner@example.org', Settings::summary_address() );
	}

	public function test_the_log_tab_is_the_default(): void {
		$_GET = array( 'page' => LogScreen::SLUG );

		$html = $this->render();

		$this->assertStringContainsString( 'nav-tab-wrapper', $html );
		$this->assertStringNotContainsString( 'name="retention_days"', $html );
	}

	public function test_multisite_reads_the_network_option(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_site_option(
			Settings::OPTION,
			array(
				'retention_days' => 15,
				'max_rows'       => 2000,
			)
		);
		update_option(
			Settings::OPTION,
			array(
				'retention_days' => 99,
				'max_rows'       => 9999,
			)
		);

		$this->assertSame( 15, Settings::get( 'retention_days' ) );
		$this->assertSame( 2000, Settings::get( 'max_rows' ) );

		Settings::update( array( 'retention_days' => '20' ) );
		$this->assertSame( 20, get_site_option( Settings::OPTION )['retention_days'] );
	}

	public function test_multisite_site_admin_cannot_save_and_sees_the_settings_read_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( current_user_can( 'manage_network_options' ) );
		$_POST    = array(
			'retention_days' => '30',
			'max_rows'       => '10000',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );

		$this->assertSame( 403, $this->dies( array( $this->screen, 'save' ) ) );
		$this->assertSame( 60, Settings::get( 'retention_days' ) );

		$_GET = array(
			'page' => LogScreen::SLUG,
			'tab'  => 'settings',
		);
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<input[^>]*name="retention_days"[^>]*readonly/', $html );
		$this->assertStringNotContainsString( 'type="submit"', $html );
	}

	/**
	 * Store a raw option value where Settings reads it.
	 *
	 * @param mixed $value The value.
	 */
	private function store( $value ): void {
		if ( is_multisite() ) {
			update_site_option( Settings::OPTION, $value );
		} else {
			update_option( Settings::OPTION, $value );
		}
	}

	/**
	 * Post the form with a valid nonce, as admin-post.php would, and return where it redirected.
	 *
	 * @param string $days The days field.
	 * @param string $rows The rows field.
	 */
	private function save_as_posted( string $days, string $rows ): string {
		$_POST    = array(
			'retention_days' => $days,
			'max_rows'       => $rows,
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SettingsScreen::SAVE_ACTION ) );
		return $this->redirect_after( array( $this->screen, 'save' ) );
	}

	/**
	 * Run a callable that redirects, and return where it redirected.
	 *
	 * @param callable $call The callable.
	 */
	private function redirect_after( callable $call ): string {
		$location = '';
		$stop     = static function ( $to ) use ( &$location ) {
			$location = $to;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			$call();
			$this->fail( 'It should redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		return $location;
	}

	/**
	 * The HTTP status a callable dies with.
	 *
	 * @param callable $call The callable.
	 */
	private function dies( callable $call ): int {
		try {
			$call();
		} catch ( \WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'Expected wp_die().' );
	}

	/**
	 * The log screen's HTML, which holds the tabs.
	 */
	private function render(): string {
		ob_start();
		( new LogScreen() )->render();
		return (string) ob_get_clean();
	}
}
