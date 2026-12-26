<?php
/**
 * Privacy export and erasure requests: created, confirmed, completed and failed, as
 * `privacy_request` events (F12).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns the status changes of core's `user_request` posts into events. An event holds the request's
 * ID, its kind and what happened, nothing else: the post's title is the person's email address, so
 * it is never read, and neither are its content or its meta (P1, SPEC §5 Must never 1). The post's
 * name is read only to tell an export from an erasure.
 */
final class PrivacyRequests {

	/** The kind of each core request action. Other actions (a plugin's own) are not recorded. */
	private const KINDS = array(
		'export_personal_data' => 'export',
		'remove_personal_data' => 'erase',
	);

	/** The action for each status a request moves to. */
	private const ACTIONS = array(
		'request-pending'   => 'requested',
		'request-confirmed' => 'confirmed',
		'request-completed' => 'completed',
		'request-failed'    => 'failed',
	);

	/**
	 * The request being confirmed through the emailed link, while core confirms it; 0 otherwise.
	 *
	 * @var int
	 */
	private int $confirming = 0;

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'transition_post_status', array( $this, 'transition' ), 10, 3 );
		// Around core's _wp_privacy_account_request_confirmed (priority 10), which sets the status.
		add_action( 'user_request_action_confirmed', array( $this, 'confirming' ), 9 );
		add_action( 'user_request_action_confirmed', array( $this, 'confirmed' ), 11 );
	}

	/**
	 * The person is confirming a request through the link core emailed them.
	 *
	 * @param mixed $request_id The request.
	 */
	public function confirming( $request_id ): void {
		$this->confirming = (int) $request_id;
	}

	/**
	 * Core has confirmed the request.
	 */
	public function confirmed(): void {
		$this->confirming = 0;
	}

	/**
	 * A post's status changed.
	 *
	 * @param mixed $new_status The new status.
	 * @param mixed $old_status The status before.
	 * @param mixed $post       The post.
	 */
	public function transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || 'user_request' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		$action = self::ACTIONS[ (string) $new_status ] ?? '';
		$kind   = self::KINDS[ $post->post_name ] ?? '';
		// A request is "requested" only when it is created; nothing in core moves one back to pending.
		if ( '' === $action || '' === $kind || ( 'requested' === $action && 'new' !== $old_status ) ) {
			return;
		}
		$this->record( $action, $kind, (int) $post->ID );
	}

	/**
	 * Record a request event.
	 *
	 * @param string $action The action.
	 * @param string $kind   `export` or `erase`.
	 * @param int    $id     The request's post ID.
	 */
	private function record( string $action, string $kind, int $id ): void {
		$event = array(
			'type'        => 'privacy_request',
			'action'      => $action,
			'summary'     => sprintf( self::formats( $kind )[ $action ], $id ),
			'object_type' => 'request',
			'object_id'   => $id,
			'data'        => array( 'kind' => $kind ),
		);
		if ( $id === $this->confirming ) {
			// The person following their emailed link is not a user, and their address and browser are theirs.
			$event['user_id'] = 0;
			$event['where']   = false;
		}
		perflog_record( $event );
	}

	/**
	 * The summary for each action, for one kind of request.
	 *
	 * @param string $kind `export` or `erase`.
	 * @return array<string, string>
	 */
	private static function formats( string $kind ): array {
		if ( 'erase' === $kind ) {
			return array(
				/* translators: %d: request ID. */
				'requested' => __( 'Erasure request #%d created', 'performant-activity-log' ),
				/* translators: %d: request ID. */
				'confirmed' => __( 'Erasure request #%d confirmed', 'performant-activity-log' ),
				/* translators: %d: request ID. */
				'completed' => __( 'Erasure request #%d completed', 'performant-activity-log' ),
				/* translators: %d: request ID. */
				'failed'    => __( 'Erasure request #%d failed', 'performant-activity-log' ),
			);
		}
		return array(
			/* translators: %d: request ID. */
			'requested' => __( 'Export request #%d created', 'performant-activity-log' ),
			/* translators: %d: request ID. */
			'confirmed' => __( 'Export request #%d confirmed', 'performant-activity-log' ),
			/* translators: %d: request ID. */
			'completed' => __( 'Export request #%d completed', 'performant-activity-log' ),
			/* translators: %d: request ID. */
			'failed'    => __( 'Export request #%d failed', 'performant-activity-log' ),
		);
	}
}
