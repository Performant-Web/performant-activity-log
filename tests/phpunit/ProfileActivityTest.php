<?php
/**
 * "My activity" on the user's own profile (#36): their own events, the 20 newest, in two queries.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\ProfileActivity;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/StoreTestCase.php';

/**
 * Covers Admin\ProfileActivity.
 */
class ProfileActivityTest extends StoreTestCase {

	/**
	 * The section under test.
	 *
	 * @var ProfileActivity
	 */
	private ProfileActivity $section;

	/**
	 * A subscriber, the current user.
	 *
	 * @var int
	 */
	private int $user;

	public function set_up() {
		parent::set_up();
		$this->section = new ProfileActivity();
		$this->user    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->user );
	}

	public function test_it_hooks_the_own_profile_only(): void {
		$this->section->hook();
		$this->assertNotFalse( has_action( 'show_user_profile', array( $this->section, 'render' ) ) );
		$this->assertFalse( has_action( 'edit_user_profile', array( $this->section, 'render' ) ) );
	}

	public function test_a_subscriber_sees_only_their_own_20_newest_events_with_the_count_in_two_queries(): void {
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->seed( $this->user, 25, 'Mine' );
		$this->seed( $other, 3, 'Theirs' );

		// A real request has loaded the autoloaded options at boot; the test suite may have flushed them.
		wp_load_alloptions();
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $watch );
		$html = $this->render( $this->user );
		remove_filter( 'query', $watch );
		$this->assertCount( 2, $queries, 'The rows and the count: ' . implode( ' | ', $queries ) );

		$this->assertStringContainsString( 'My activity', $html );
		$this->assertSame( 20, substr_count( $html, '<tr class="perflog-profile-event">' ) );
		$this->assertStringContainsString( 'Mine 25<', $html );
		$this->assertStringContainsString( 'Mine 6<', $html );
		$this->assertStringNotContainsString( 'Mine 5<', $html );
		$this->assertLessThan( strpos( $html, 'Mine 24<' ), strpos( $html, 'Mine 25<' ), 'Newest first.' );
		$this->assertStringNotContainsString( 'Theirs', $html );
		$this->assertStringContainsString( 'Showing 20 of 25', $html );
		$this->assertStringContainsString( '<time datetime="', $html );
		$this->assertStringContainsString( '203.0.113.0', $html );
		$this->assertStringContainsString( 'Firefox on Linux', $html );
		$this->assertStringNotContainsString( 'tools.php?page=perflog', $html, 'A subscriber gets no link to the log.' );
	}

	public function test_a_user_who_can_view_the_log_gets_a_link_filtered_to_themselves(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$this->seed( $admin, 1, 'Mine' );
		$html = $this->render( $admin );
		$this->assertStringContainsString( 'tools.php?page=perflog&#038;user_id=' . $admin, $html );
	}

	public function test_another_users_profile_has_no_section(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->seed( $this->user, 2, 'Theirs' );
		$this->assertSame( '', $this->render( $this->user ) );
	}

	public function test_no_events_says_so(): void {
		$html = $this->render( $this->user );
		$this->assertStringContainsString( 'No activity recorded for your account yet.', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_a_missing_table_says_so_and_nothing_else(): void {
		$this->drop_table();
		$html = $this->render( $this->user );
		$this->assertStringContainsString( 'Your activity can&#039;t be shown right now.', $html );
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringNotContainsString( 'Repair', $html );
	}

	public function test_a_script_summary_is_escaped(): void {
		Store::insert_many( array( $this->own( 1, '<script>alert(1)</script>' ) ) );
		$html = $this->render( $this->user );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_a_failed_login_on_the_account_is_listed_without_ip_or_browser(): void {
		Store::insert_many(
			array(
				array_merge(
					$this->own( 1, 'Failed login for sub (3 times)' ),
					array(
						'type'     => 'auth',
						'action'   => 'login_failed',
						'ip'       => '198.51.100.7',
						'ua_short' => 'Curl on Unknown',
					)
				),
			)
		);
		$html = $this->render( $this->user );
		$this->assertStringContainsString( 'Failed login for sub (3 times)', $html );
		$this->assertStringNotContainsString( '198.51.100.7', $html );
		$this->assertStringNotContainsString( 'Curl on Unknown', $html );
	}

	/**
	 * The section's HTML for a profile.
	 *
	 * @param int $user_id Whose profile.
	 */
	private function render( int $user_id ): string {
		ob_start();
		$this->section->render( get_userdata( $user_id ) );
		return (string) ob_get_clean();
	}

	/**
	 * Write events "$prefix 1" … "$prefix $count" for a user, one minute apart, the last the newest.
	 *
	 * @param int    $user_id User.
	 * @param int    $count   Events.
	 * @param string $prefix  Summary prefix.
	 */
	private function seed( int $user_id, int $count, string $prefix ): void {
		$events = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$events[] = array_merge( $this->own( $i, $prefix . ' ' . $i ), array( 'user_id' => $user_id ) );
		}
		Store::insert_many( $events );
	}

	/**
	 * One event of the current subscriber, $minute minutes after a fixed start.
	 *
	 * @param int    $minute  Minutes after the start.
	 * @param string $summary Summary.
	 * @return array<string, mixed>
	 */
	private function own( int $minute, string $summary ): array {
		return $this->event(
			array(
				'ts'         => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 00:00:00 UTC' ) + 60 * $minute ),
				'user_id'    => $this->user,
				'user_label' => 'sub',
				'object_id'  => (string) $minute,
				'summary'    => $summary,
			)
		);
	}
}
