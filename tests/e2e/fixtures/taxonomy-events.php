<?php
/**
 * Test-only: the terms and events for tests/e2e/taxonomy-events.spec.ts. Run with
 * `wp eval-file <this file> setup|cleanup`.
 *
 * - setup: create the category "Before rename", empty the events table, print the category's ID.
 * - cleanup: delete the category.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'setup' === $perflog_action ) {
	$perflog_term = wp_insert_term( 'Before rename', 'category' );
	if ( is_wp_error( $perflog_term ) ) {
		$perflog_term = array( 'term_id' => (int) get_term_by( 'name', 'Before rename', 'category' )->term_id );
	}
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line( (string) $perflog_term['term_id'] );
	return;
}

if ( 'cleanup' === $perflog_action ) {
	foreach ( array( 'Before rename', 'After rename' ) as $perflog_name ) {
		$perflog_found = get_term_by( 'name', $perflog_name, 'category' );
		if ( $perflog_found ) {
			wp_delete_term( $perflog_found->term_id, 'category' );
		}
	}
	return;
}

WP_CLI::error( 'Usage: wp eval-file taxonomy-events.php setup|cleanup' );
