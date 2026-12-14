<?php
/**
 * Test-only: the store's currency and the events table for
 * tests/e2e/woocommerce-settings-events.spec.ts. Run with
 * `wp eval-file <this file> setup|read|cleanup [currency]`.
 *
 * - setup: without WooCommerce, print `{"woocommerce":false}`. Otherwise set the currency to GBP, empty
 *   the table (creating it if needed), and print `{"woocommerce":true,"currency":<the one before>}`.
 * - read: print the currency's woocommerce events as JSON: action, summary and data, newest first.
 * - cleanup <currency>: put the currency back.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'setup' === $perflog_action ) {
	if ( ! class_exists( 'WooCommerce' ) ) {
		WP_CLI::line( (string) wp_json_encode( array( 'woocommerce' => false ) ) );
		return;
	}
	$perflog_before = (string) get_option( 'woocommerce_currency', 'USD' );
	update_option( 'woocommerce_currency', 'GBP' );
	// This WP-CLI run's own events are not the test's: write them now, before the table is emptied.
	Recorder::flush();
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line(
		(string) wp_json_encode(
			array(
				'woocommerce' => true,
				'currency'    => $perflog_before,
			)
		)
	);
	return;
}

if ( 'cleanup' === $perflog_action ) {
	update_option( 'woocommerce_currency', sanitize_text_field( $args[1] ?? 'USD' ) );
	return;
}

if ( 'read' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file woocommerce-settings-events.php setup|read|cleanup <currency>' );
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'woocommerce',
	'object_type' => 'option',
	'object_id'   => 'woocommerce_currency',
);
foreach ( Store::query( $perflog_args )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'  => $perflog_row['action'],
		'summary' => $perflog_row['summary'],
		'data'    => $perflog_row['data'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
