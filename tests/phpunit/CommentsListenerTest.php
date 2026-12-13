<?php
/**
 * Listeners\Comments: comment moderation (F1; issue #17).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Comments.
 */
class CommentsListenerTest extends RecorderTestCase {

	/**
	 * The moderator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * The post the comments are on.
	 *
	 * @var int
	 */
	private int $post;

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->post  = self::factory()->post->create( array( 'post_title' => 'Hello world' ) );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	/**
	 * Each transition the issue lists, as (old status, call, expected action, summary).
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public function transitions(): array {
		return array(
			'pending to approved' => array( '0', 'approve', 'approved', 'Approved a comment on “Hello world”' ),
			'approved to pending' => array( '1', 'hold', 'unapproved', 'Unapproved a comment on “Hello world”' ),
			'approved to spam'    => array( '1', 'spam', 'spam', 'Marked a comment on “Hello world” as spam' ),
			'approved to trash'   => array( '1', 'trash', 'trashed', 'Moved a comment on “Hello world” to the trash' ),
			'trash to approved'   => array( 'trash', 'approve', 'restored', 'Restored a comment on “Hello world” from the trash' ),
			'spam to approved'    => array( 'spam', 'approve', 'not_spam', 'Marked a comment on “Hello world” as not spam' ),
			'spam to pending'     => array( 'spam', 'hold', 'not_spam', 'Marked a comment on “Hello world” as not spam' ),
			'trash to spam'       => array( 'trash', 'spam', 'restored', 'Restored a comment on “Hello world” from the trash' ),
			'pending to trash'    => array( '0', 'trash', 'trashed', 'Moved a comment on “Hello world” to the trash' ),
			'pending to spam'     => array( '0', 'spam', 'spam', 'Marked a comment on “Hello world” as spam' ),
		);
	}

	/**
	 * A status change gives the listed action.
	 *
	 * @dataProvider transitions
	 *
	 * @param string $old     The status before.
	 * @param string $status  The status to set.
	 * @param string $action  The action expected.
	 * @param string $summary The summary expected.
	 */
	public function test_each_transition_gives_its_action( string $old, string $status, string $action, string $summary ) {
		$id = $this->comment( $old );
		wp_set_comment_status( $id, $status );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'comment', $action, $summary, 'comment', (string) $id, $this->admin ), $this->shape( $rows[0] ) );
		$this->assertSame( array( 'post_id' => $this->post ), $rows[0]['data'] );
	}

	public function test_untrashing_and_unspamming_give_restored_and_not_spam() {
		$trashed = $this->comment( '1' );
		$spammed = $this->comment( '1' );
		wp_trash_comment( $trashed );
		wp_spam_comment( $spammed );
		$this->forget_buffer();
		wp_untrash_comment( $trashed );
		wp_unspam_comment( $spammed );

		$this->assertSame( array( 'not_spam', 'restored' ), array_column( $this->flushed_rows(), 'action' ) );
	}

	public function test_edit_and_permanent_delete_are_recorded_once_each() {
		$id = $this->comment( '1' );
		wp_update_comment(
			array(
				'comment_ID'      => $id,
				'comment_content' => 'Changed words',
			)
		);
		wp_delete_comment( $id, true );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'comment', 'edited', 'Edited a comment on “Hello world”', 'comment', (string) $id, $this->admin ),
				array( 'comment', 'deleted', 'Deleted a comment on “Hello world” permanently', 'comment', (string) $id, $this->admin ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
	}

	public function test_deleting_a_trashed_comment_is_deleted_not_restored() {
		$id = $this->comment( 'trash' );
		wp_delete_comment( $id, true );

		$this->assertSame( array( 'deleted' ), array_column( $this->flushed_rows(), 'action' ) );
	}

	public function test_a_new_comment_approved_or_pending_records_nothing_and_writes_nothing() {
		wp_set_current_user( 0 );
		// Two comments in a row would be a flood; WordPress would stop the second.
		remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		foreach ( array( 1, 0 ) as $approved ) {
			wp_new_comment(
				array(
					'comment_post_ID'      => $this->post,
					'comment_author'       => 'Visitor',
					'comment_author_email' => 'visitor@example.com',
					'comment_author_url'   => '',
					'comment_content'      => 'A visitor comment ' . $approved,
					'comment_approved'     => $approved,
				)
			);
		}

		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_nothing_of_the_commenter_is_stored() {
		$id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $this->post,
				'comment_approved'     => '0',
				'comment_content'      => 'Zanzibar-text-8841',
				'comment_author'       => 'Quixotic-Name-5531',
				'comment_author_email' => 'distinct-7720@example.org',
				'comment_author_url'   => 'https://site-6630.example.org',
				'comment_author_IP'    => '198.51.100.99',
			)
		);
		$this->forget_buffer();
		wp_set_comment_status( $id, 'approve' );
		wp_update_comment(
			array(
				'comment_ID'      => $id,
				'comment_content' => 'Zanzibar-text-8841 edited',
			)
		);
		wp_set_comment_status( $id, 'spam' );
		wp_delete_comment( $id, true );
		$rows = $this->flushed_rows();

		$this->assertCount( 4, $rows );
		$json = (string) wp_json_encode( $rows );
		foreach ( array( 'Zanzibar', 'Quixotic', 'distinct-7720', 'site-6630', '198.51.100.99' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json );
		}
	}

	public function test_approving_120_comments_in_one_request_is_100_events_and_an_overflow() {
		$ids = self::factory()->comment->create_many(
			120,
			array(
				'comment_post_ID'  => $this->post,
				'comment_approved' => '0',
			)
		);
		$this->forget_buffer();
		foreach ( $ids as $id ) {
			wp_set_comment_status( $id, 'approve' );
		}
		Recorder::flush();

		$this->assertSame( 101, Store::query()['total'] );
		$comments = Store::query(
			array(
				'type'     => 'comment',
				'per_page' => 100,
			)
		)['rows'];
		$this->assertSame( array( 'approved' ), array_values( array_unique( array_column( $comments, 'action' ) ) ) );
		$this->assertCount( 100, $comments );
		$overflow = Store::query( array( 'type' => 'system' ) )['rows'];
		$this->assertSame( array( 'overflow' ), array_column( $overflow, 'action' ) );
		$this->assertSame( 20, $overflow[0]['data']['not_recorded'] );
	}

	/**
	 * A comment on the post with the given status, with the buffer emptied after.
	 *
	 * @param string $status comment_approved: '0', '1', 'spam' or 'trash'.
	 * @return int
	 */
	private function comment( string $status ): int {
		$id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post,
				'comment_approved' => $status,
			)
		);
		if ( 'trash' === $status ) {
			// wp_untrash_comment() restores the status kept when the comment was trashed.
			add_comment_meta( $id, '_wp_trash_meta_status', '1' );
		}
		$this->forget_buffer();
		return (int) $id;
	}

	/**
	 * The fields the issue lists, plus who.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'] );
	}
}
