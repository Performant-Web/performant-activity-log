<?php
/**
 * Listeners\PrivacyRequests: privacy export and erasure requests (F12; issue #267).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\PrivacyRequests.
 */
class PrivacyRequestsListenerTest extends RecorderTestCase {

	private const EMAIL = 'person@example.com';

	/**
	 * The administrator handling the requests.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
		$this->forget_buffer();
	}

	public function test_an_administrator_creating_an_export_request_gives_requested() {
		$id   = $this->request( 'export_personal_data' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'privacy_request', 'requested', "Export request #{$id} created", 'request', (string) $id, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'kind' => 'export' ), $rows[0]['data'] );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
		$this->assert_no_person( $rows );
	}

	public function test_confirming_through_the_emailed_link_is_system_with_no_where() {
		$id = $this->request( 'export_personal_data' );
		$this->forget_buffer();

		// What wp-login.php?action=confirmaction does once the key is valid; the person may be logged in.
		do_action( 'user_request_action_confirmed', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as core does.
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'privacy_request', 'confirmed', "Export request #{$id} confirmed", 'request', (string) $id, 0 ), $this->shape( $rows[0] ) );
		$this->assertSame( 'System', $rows[0]['user_label'] );
		$this->assertSame( array( '', '' ), array( $rows[0]['ip'], $rows[0]['ua_short'] ) );
		$this->assert_no_person( $rows );
	}

	public function test_completing_gives_completed_by_the_administrator() {
		$id = $this->request( 'export_personal_data' );
		$this->forget_buffer();

		_wp_privacy_completed_request( $id );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'privacy_request', 'completed', "Export request #{$id} completed", 'request', (string) $id, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'kind' => 'export' ), $rows[0]['data'] );
		$this->assert_no_person( $rows );
	}

	public function test_marking_failed_gives_failed() {
		$id = $this->request( 'export_personal_data' );
		$this->forget_buffer();

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'request-failed',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'privacy_request', 'failed', "Export request #{$id} failed", 'request', (string) $id, $this->admin ), $this->shape( $rows[0] ) );
		$this->assert_no_person( $rows );
	}

	public function test_an_erasure_request_is_of_kind_erase() {
		$id = $this->request( 'remove_personal_data' );
		_wp_privacy_completed_request( $id );
		$rows = $this->flushed_rows();

		$this->assertSame( array( 'completed', 'requested' ), array_column( $rows, 'action' ) );
		$this->assertSame( array( 'erase', 'erase' ), array_column( array_column( $rows, 'data' ), 'kind' ) );
		$this->assertSame( "Erasure request #{$id} completed", $rows[0]['summary'] );
		$this->assertSame( "Erasure request #{$id} created", $rows[1]['summary'] );
		$this->assert_no_person( $rows );
	}

	public function test_deleting_a_request_gives_no_event() {
		$id = $this->request( 'export_personal_data' );
		$this->forget_buffer();

		wp_delete_post( $id, true );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_completing_a_request_again_gives_no_second_event() {
		$id = $this->request( 'export_personal_data' );
		_wp_privacy_completed_request( $id );
		$this->forget_buffer();

		_wp_privacy_completed_request( $id );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_normal_post_status_change_gives_no_privacy_request_event() {
		$post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->forget_buffer();

		wp_publish_post( $post );

		$this->assertSame( array(), array_filter( $this->flushed_rows(), static fn ( $row ) => 'privacy_request' === $row['type'] ) );
	}

	/**
	 * Create a request for the person, as the Tools screens do.
	 *
	 * @param string $action The request's action.
	 * @return int
	 */
	private function request( string $action ): int {
		$id = wp_create_user_request( self::EMAIL, $action );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * No row holds the person's email address or its name part.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 */
	private function assert_no_person( array $rows ): void {
		foreach ( $rows as $row ) {
			$this->assertStringNotContainsString( 'person', (string) wp_json_encode( $row ) );
		}
	}

	/**
	 * The parts of a row the tests compare.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'] );
	}
}
