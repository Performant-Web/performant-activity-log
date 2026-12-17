<?php
/**
 * The weekly summary's send (#197, SPEC F8, Must never 3).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\StoreSummary;
use Performant\ActivityLog\SummaryEmail;
use Performant\ActivityLog\WeeklySummary;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * WeeklySummary schedules the weekly event with the switch, sends one mail a week through
 * wp_mail() (captured with pre_wp_mail), and records a failed send once.
 */
class WeeklySummaryTest extends RecorderTestCase {

	/**
	 * The mails wp_mail() was asked to send.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: true sends, false fails.
	 *
	 * @var bool
	 */
	private bool $mail_works = true;

	public function set_up() {
		parent::set_up();
		delete_site_option( Settings::OPTION );
		delete_option( Settings::OPTION );
		delete_option( WeeklySummary::LAST_OPTION );
		wp_clear_scheduled_hook( WeeklySummary::HOOK );
		$this->mails      = array();
		$this->mail_works = true;
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		wp_clear_scheduled_hook( WeeklySummary::HOOK );
		parent::tear_down();
	}

	/**
	 * Keep the mail instead of sending it; fail as PHPMailer does when asked to.
	 *
	 * @param null|bool            $short_circuit Null.
	 * @param array<string, mixed> $atts          The wp_mail() arguments.
	 */
	public function capture_mail( $short_circuit, $atts ) {
		unset( $short_circuit );
		$this->mails[] = $atts;
		if ( ! $this->mail_works ) {
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP Error: Could not send to ' . $atts['to'] . '.', $atts ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as wp_mail() does.
		}
		return $this->mail_works;
	}

	public function test_switch_on_schedules_a_weekly_event_a_week_ahead(): void {
		$this->switch_to( 1 );
		$this->assertSame( 'weekly', wp_get_schedule( WeeklySummary::HOOK ) );
		$this->assertEqualsWithDelta( time() + WEEK_IN_SECONDS, wp_next_scheduled( WeeklySummary::HOOK ), 60 );
	}

	public function test_saving_again_keeps_the_first_run(): void {
		$this->switch_to( 1 );
		$first = wp_next_scheduled( WeeklySummary::HOOK );
		WeeklySummary::sync();
		$this->assertSame( $first, wp_next_scheduled( WeeklySummary::HOOK ) );
	}

	public function test_switch_off_clears_the_event(): void {
		$this->switch_to( 1 );
		$this->switch_to( 0 );
		$this->assertFalse( wp_next_scheduled( WeeklySummary::HOOK ) );
	}

	public function test_deactivation_clears_the_event(): void {
		$this->switch_to( 1 );
		do_action( 'deactivate_' . plugin_basename( PERFLOG_FILE ), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as deactivate_plugins() does.
		$this->assertFalse( wp_next_scheduled( WeeklySummary::HOOK ) );
	}

	/**
	 * Saved from another site of the network, the event goes on the main site.
	 *
	 * @group ms-required
	 */
	public function test_saved_from_a_subsite_it_is_scheduled_on_the_main_site(): void {
		$this->skipWithoutMultisite();
		$site = self::factory()->blog->create();

		switch_to_blog( $site );
		$this->switch_to( 1 );
		$on_subsite = wp_next_scheduled( WeeklySummary::HOOK );
		restore_current_blog();

		$this->assertFalse( $on_subsite );
		$this->assertSame( 'weekly', wp_get_schedule( WeeklySummary::HOOK ) );
	}

	public function test_a_run_sends_one_mail_with_the_summary_then_nothing_the_same_day(): void {
		Settings::update(
			array(
				'weekly_summary' => '1',
				'summary_email'  => 'owner@example.com',
			)
		);
		$this->record_events( 3 );

		do_action( WeeklySummary::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- our cron hook, fired as WP-Cron does.
		do_action( WeeklySummary::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- our cron hook, fired as WP-Cron does.

		$this->assertCount( 1, $this->mails, 'one mail, the second run sends nothing' );
		$mail = $this->mails[0];
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertSame( $this->expected_subject(), $mail['subject'] );
		$this->assertStringContainsString( 'content: 3', $mail['message'] );
		$this->assertStringContainsString( admin_url( 'tools.php?page=perflog' ), $mail['message'] );
		$this->assertEmpty( $mail['headers'], 'plain text, the site\'s own From' );
		$this->assertEqualsWithDelta( time(), (int) get_option( WeeklySummary::LAST_OPTION ), 60 );
	}

	public function test_the_body_is_summary_emails(): void {
		Settings::update( array( 'weekly_summary' => '1' ) );
		$this->record_events( 2 );
		$now  = time();
		$week = StoreSummary::week( gmdate( 'Y-m-d H:i:s', $now - WEEK_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $now ) );

		WeeklySummary::run();

		$format = (string) get_option( 'date_format' );
		$this->assertSame( SummaryEmail::body( $week, admin_url( 'tools.php?page=perflog' ), wp_date( $format, $now - WEEK_IN_SECONDS ), wp_date( $format, $now ) ), $this->mails[0]['message'] );
		$this->assertSame( Settings::summary_address(), $this->mails[0]['to'] );
	}

	public function test_a_run_after_six_days_sends_again(): void {
		Settings::update( array( 'weekly_summary' => '1' ) );
		update_option( WeeklySummary::LAST_OPTION, time() - 6 * DAY_IN_SECONDS - 1, false );
		$this->record_events( 1 );

		WeeklySummary::run();

		$this->assertCount( 1, $this->mails );
	}

	public function test_a_week_with_no_events_sends_nothing(): void {
		Settings::update( array( 'weekly_summary' => '1' ) );
		WeeklySummary::run();
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_missing_table_sends_nothing_and_prints_nothing(): void {
		Settings::update( array( 'weekly_summary' => '1' ) );
		$this->drop_table();

		ob_start();
		WeeklySummary::run();
		$printed = ob_get_clean();

		$this->assertSame( '', $printed );
		$this->assertSame( array(), $this->mails );
	}

	public function test_switch_off_sends_nothing_and_clears_the_event(): void {
		wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', WeeklySummary::HOOK );
		$this->record_events( 2 );

		WeeklySummary::run();

		$this->assertSame( array(), $this->mails );
		$this->assertFalse( wp_next_scheduled( WeeklySummary::HOOK ) );
	}

	public function test_a_failed_send_is_recorded_once_without_the_address_and_not_retried(): void {
		$this->switch_to( 1 );
		Settings::update( array( 'summary_email' => 'Owner@Example.com' ) );
		$this->record_events( 1 );
		$this->mail_works = false;
		$next             = wp_next_scheduled( WeeklySummary::HOOK );

		WeeklySummary::run();
		WeeklySummary::run();

		$failures = array_values( array_filter( $this->flushed_rows(), static fn( $row ) => 'summary_failed' === $row['action'] ) );
		$this->assertCount( 1, $this->mails, 'no retry' );
		$this->assertCount( 1, $failures );
		$this->assertSame( 'system', $failures[0]['type'] );
		$this->assertSame( 'The weekly summary email could not be sent.', $failures[0]['summary'] );
		$this->assertSame( 'SMTP Error: Could not send to [address].', $failures[0]['data']['reason'] );
		$this->assertStringNotContainsStringIgnoringCase( 'owner@example.com', wp_json_encode( $failures[0] ) );
		$this->assertSame( $next, wp_next_scheduled( WeeklySummary::HOOK ), 'the next attempt is the weekly run' );
	}

	/**
	 * Save the switch as the settings screen does, then sync the schedule.
	 *
	 * @param int $on 1 or 0.
	 */
	private function switch_to( int $on ): void {
		Settings::update( array( 'weekly_summary' => (string) $on ) );
		WeeklySummary::sync();
	}

	/**
	 * Write some content events into the table.
	 *
	 * @param int $count How many.
	 */
	private function record_events( int $count ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			perflog_record( $this->recordable( "Event {$i}" ) );
		}
		Recorder::flush();
	}

	/**
	 * The subject #196 builds for the week ending now.
	 */
	private function expected_subject(): string {
		$format = (string) get_option( 'date_format' );
		$name   = is_multisite() ? get_network()->site_name : get_option( 'blogname' );
		$now    = time();
		return SummaryEmail::subject( array(), wp_specialchars_decode( $name, ENT_QUOTES ), wp_date( $format, $now - WEEK_IN_SECONDS ), wp_date( $format, $now ) );
	}
}
