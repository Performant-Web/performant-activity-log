<?php
/**
 * Comment moderation: comments approved, unapproved, marked as spam or not, trashed, restored,
 * edited and deleted, as `comment` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's comment moderation hooks into events (F1). A visitor posting a comment is not
 * moderation and is not recorded. An event points at the comment by ID and names the post it is on;
 * the comment's text and its author's name, email, website and IP are never stored (P7).
 */
final class Comments {

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'transition_comment_status', array( $this, 'transition' ), 10, 3 );
		add_action( 'edit_comment', array( $this, 'edited' ), 10, 2 );
		add_action( 'delete_comment', array( $this, 'deleted' ), 10, 2 );
	}

	/**
	 * A comment's status changed.
	 *
	 * @param mixed $new_status The new status.
	 * @param mixed $old_status The status before.
	 * @param mixed $comment    The comment.
	 */
	public function transition( $new_status, $old_status, $comment ): void {
		$action = self::action( (string) $new_status, (string) $old_status );
		if ( '' !== $action && $comment instanceof \WP_Comment ) {
			self::record( $action, (int) $comment->comment_ID, (int) $comment->comment_post_ID );
		}
	}

	/**
	 * A comment was edited.
	 *
	 * @param mixed $comment_id The comment.
	 * @param mixed $data       The comment's fields as saved.
	 */
	public function edited( $comment_id, $data = array() ): void {
		$post_id = is_array( $data ) && isset( $data['comment_post_ID'] ) ? (int) $data['comment_post_ID'] : 0;
		if ( 0 === $post_id ) {
			$comment = get_comment( (int) $comment_id );
			$post_id = $comment instanceof \WP_Comment ? (int) $comment->comment_post_ID : 0;
		}
		self::record( 'edited', (int) $comment_id, $post_id );
	}

	/**
	 * A comment is about to be deleted for good.
	 *
	 * @param mixed $comment_id The comment.
	 * @param mixed $comment    The comment.
	 */
	public function deleted( $comment_id, $comment = null ): void {
		$post_id = $comment instanceof \WP_Comment ? (int) $comment->comment_post_ID : 0;
		self::record( 'deleted', (int) $comment_id, $post_id );
	}

	/**
	 * The action for a status change, by the first rule that matches; '' for none. WordPress also
	 * reports a deletion as a change to `delete`: that is recorded on delete_comment instead.
	 *
	 * @param string $to   The new status.
	 * @param string $from The status before.
	 * @return string
	 */
	private static function action( string $to, string $from ): string {
		$by_new = array(
			'approved'   => 'approved',
			'unapproved' => 'unapproved',
			'spam'       => 'spam',
			'trash'      => 'trashed',
		);
		if ( ! isset( $by_new[ $to ] ) ) {
			return '';
		}
		if ( 'trash' === $from ) {
			return 'restored';
		}
		if ( 'spam' === $from ) {
			return 'not_spam';
		}
		return $by_new[ $to ];
	}

	/**
	 * Record a comment event.
	 *
	 * @param string $action  The action.
	 * @param int    $id      The comment.
	 * @param int    $post_id The post it is on.
	 */
	private static function record( string $action, int $id, int $post_id ): void {
		// The raw title, as content events show it: the_title's filters would texturize and prefix it.
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		$title   = $post instanceof \WP_Post ? trim( $post->post_title ) : '';
		$title   = '' !== $title ? $title : __( '(no title)', 'performant-activity-log' );
		$formats = array(
			/* translators: %s: post title. */
			'restored'   => __( 'Restored a comment on “%s” from the trash', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'not_spam'   => __( 'Marked a comment on “%s” as not spam', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'approved'   => __( 'Approved a comment on “%s”', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'unapproved' => __( 'Unapproved a comment on “%s”', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'spam'       => __( 'Marked a comment on “%s” as spam', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'trashed'    => __( 'Moved a comment on “%s” to the trash', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'edited'     => __( 'Edited a comment on “%s”', 'performant-activity-log' ),
			/* translators: %s: post title. */
			'deleted'    => __( 'Deleted a comment on “%s” permanently', 'performant-activity-log' ),
		);
		perflog_record(
			array(
				'type'        => 'comment',
				'action'      => $action,
				'summary'     => sprintf( $formats[ $action ], $title ),
				'object_type' => 'comment',
				'object_id'   => $id,
				'data'        => array( 'post_id' => $post_id ),
			)
		);
	}
}
