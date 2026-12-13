<?php
/**
 * Test-only: fixtures and the events table for tests/e2e/media-comment-events.spec.ts. Run with
 * `wp eval-file <this file> setup|read|cleanup`.
 *
 * - setup: a post with one pending comment and an image in the library, then an empty table. Prints
 *   the comment and attachment IDs as JSON.
 * - read: print the media and comment events as JSON: type, action, object type and ID, newest first.
 * - cleanup: delete what setup made.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';
$perflog_title  = 'Media comment e2e';

if ( 'cleanup' === $perflog_action || 'setup' === $perflog_action ) {
	$perflog_old = get_posts(
		array(
			'title'       => $perflog_title,
			'post_type'   => array( 'post', 'attachment' ),
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	);
	foreach ( $perflog_old as $perflog_id ) {
		wp_delete_post( $perflog_id, true );
	}
	if ( 'cleanup' === $perflog_action ) {
		return;
	}

	$perflog_post    = wp_insert_post(
		array(
			'post_title'  => $perflog_title,
			'post_status' => 'publish',
		)
	);
	$perflog_comment = wp_insert_comment(
		array(
			'comment_post_ID'      => $perflog_post,
			'comment_author'       => 'E2E visitor',
			'comment_author_email' => 'e2e-visitor@example.com',
			'comment_content'      => 'Please approve me.',
			'comment_approved'     => 0,
		)
	);
	// A 1×1 PNG.
	$perflog_png    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a fixed test image.
	$perflog_upload = wp_upload_bits( 'perflog-e2e.png', null, (string) $perflog_png );
	$perflog_image  = wp_insert_attachment(
		array(
			'post_title'     => $perflog_title,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		),
		$perflog_upload['file']
	);

	Store::install();
	// The upload above is an event of its own: write it now, so the table starts empty.
	Recorder::flush();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line(
		(string) wp_json_encode(
			array(
				'comment'    => (int) $perflog_comment,
				'attachment' => (int) $perflog_image,
			)
		)
	);
	return;
}

if ( 'read' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file media-comment-events.php setup|read|cleanup' );
}

$perflog_rows = array();
foreach ( array( 'media', 'comment' ) as $perflog_type ) {
	foreach ( Store::query( array( 'type' => $perflog_type ) )['rows'] as $perflog_row ) {
		$perflog_rows[] = array(
			'type'        => $perflog_row['type'],
			'action'      => $perflog_row['action'],
			'object_type' => $perflog_row['object_type'],
			'object_id'   => $perflog_row['object_id'],
		);
	}
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
