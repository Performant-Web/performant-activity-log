<?php
/**
 * Test-only: a product and the events table for tests/e2e/woocommerce-product-events.spec.ts. Run
 * with `wp eval-file <this file> setup|read|cleanup [product ID]`.
 *
 * - setup: without WooCommerce, print `{"woocommerce":false}`. Otherwise create a published simple
 *   product priced 10, empty the table (creating it if needed), and print `{"woocommerce":true,"id":<ID>}`.
 * - read <ID>: print the product's woocommerce events as JSON: action, summary and data, newest first.
 * - cleanup <ID>: delete the product.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( 'setup' === $perflog_action ) {
	if ( ! class_exists( 'WC_Product_Simple' ) ) {
		WP_CLI::line( (string) wp_json_encode( array( 'woocommerce' => false ) ) );
		return;
	}
	$perflog_product = new WC_Product_Simple();
	$perflog_product->set_name( 'E2E price product' );
	$perflog_product->set_status( 'publish' );
	$perflog_product->set_regular_price( '10' );
	$perflog_product->save();
	// This WP-CLI run's own events are not the test's: write them now, before the table is emptied.
	Recorder::flush();
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line(
		(string) wp_json_encode(
			array(
				'woocommerce' => true,
				'id'          => $perflog_product->get_id(),
			)
		)
	);
	return;
}

if ( ! in_array( $perflog_action, array( 'read', 'cleanup' ), true ) || ! isset( $args[1] ) ) {
	WP_CLI::error( 'Usage: wp eval-file woocommerce-product-events.php setup|read <ID>|cleanup <ID>' );
}

if ( 'cleanup' === $perflog_action ) {
	wp_delete_post( (int) $args[1], true );
	return;
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'woocommerce',
	'object_type' => 'product',
	'object_id'   => (string) (int) $args[1],
);
foreach ( Store::query( $perflog_args )['rows'] as $perflog_row ) {
	$perflog_rows[] = array(
		'action'  => $perflog_row['action'],
		'summary' => $perflog_row['summary'],
		'data'    => $perflog_row['data'],
	);
}
WP_CLI::line( (string) wp_json_encode( $perflog_rows ) );
