<?php
/**
 * Test-only: an order and the events table for tests/e2e/woocommerce-order-events.spec.ts. Run with
 * `wp eval-file <this file> setup|read|cleanup [order ID]`.
 *
 * - setup: without WooCommerce, print `{"woocommerce":false}`. Otherwise create a Processing order
 *   with one product line, empty the table (creating it if needed), and print
 *   `{"woocommerce":true,"id":<ID>,"edit":"<the order's admin edit URL>"}`.
 * - read <ID>: print the order's woocommerce events as JSON: action, summary and data, newest first.
 * - cleanup <ID>: delete the order and its product.
 *
 * @package Performant\ActivityLog
 */

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';
// WP-CLI with WooCommerce is near the dev stack's 128M, and making an order sends its emails too.
wp_raise_memory_limit( 'admin' );

if ( 'setup' === $perflog_action ) {
	if ( ! class_exists( 'WC_Order' ) ) {
		WP_CLI::line( (string) wp_json_encode( array( 'woocommerce' => false ) ) );
		return;
	}
	$perflog_product = new WC_Product_Simple();
	$perflog_product->set_name( 'E2E order product' );
	$perflog_product->set_status( 'publish' );
	$perflog_product->set_regular_price( '10' );
	$perflog_product->save();
	$perflog_order = new WC_Order();
	$perflog_order->add_product( $perflog_product, 1 );
	$perflog_order->set_billing_first_name( 'E2E' );
	$perflog_order->set_billing_email( 'e2e-order@example.com' );
	$perflog_order->calculate_totals( false );
	$perflog_order->set_status( 'processing' );
	$perflog_order->save();
	$perflog_order->update_meta_data( '_perflog_e2e_product', $perflog_product->get_id() );
	$perflog_order->save_meta_data();
	// This WP-CLI run's own events are not the test's: write them now, before the table is emptied.
	Recorder::flush();
	Store::install();
	$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	WP_CLI::line(
		(string) wp_json_encode(
			array(
				'woocommerce' => true,
				'id'          => $perflog_order->get_id(),
				'edit'        => OrderUtil::get_order_admin_edit_url( $perflog_order->get_id() ),
			)
		)
	);
	return;
}

if ( ! in_array( $perflog_action, array( 'read', 'cleanup' ), true ) || ! isset( $args[1] ) ) {
	WP_CLI::error( 'Usage: wp eval-file woocommerce-order-events.php setup|read <ID>|cleanup <ID>' );
}

if ( 'cleanup' === $perflog_action ) {
	$perflog_order = wc_get_order( (int) $args[1] );
	if ( $perflog_order instanceof WC_Order ) {
		wp_delete_post( (int) $perflog_order->get_meta( '_perflog_e2e_product' ), true );
		$perflog_order->delete( true );
	}
	return;
}

$perflog_rows = array();
$perflog_args = array(
	'type'        => 'woocommerce',
	'object_type' => 'shop_order',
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
