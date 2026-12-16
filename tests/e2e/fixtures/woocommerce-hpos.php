<?php
/**
 * Test-only: WooCommerce's order tables (HPOS) for tests/e2e/woocommerce-hpos.spec.ts. Run with
 * `wp eval-file <this file> setup|compatible|cleanup [yes|no]`.
 *
 * - setup: without WooCommerce, print `{"woocommerce":false}`. Otherwise create the order tables if
 *   needed, turn HPOS on and print `{"woocommerce":true,"before":<the setting before>}`.
 * - compatible [cart_checkout_blocks]: print FeaturesUtil's compatible, incompatible and uncertain plugins
 *   for HPOS (or the cart and checkout blocks), as JSON.
 * - cleanup <yes|no>: put the setting back.
 *
 * `wp wc hpos enable` would do what setup does, but it runs out of memory on the dev stack (128M), and
 * the issue (#62) allows the option where the command can't be used.
 *
 * @package Performant\ActivityLog
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

$perflog_action = $args[0] ?? '';
$perflog_option = 'woocommerce_custom_orders_table_enabled';

if ( 'setup' === $perflog_action ) {
	if ( ! class_exists( FeaturesUtil::class ) ) {
		WP_CLI::line( (string) wp_json_encode( array( 'woocommerce' => false ) ) );
		return;
	}
	$perflog_before       ='yes' === get_option( $perflog_option ) ? 'yes' : 'no';
	$perflog_synchronizer = wc_get_container()->get( DataSynchronizer::class );
	if ( ! $perflog_synchronizer->check_orders_table_exists() ) {
		$perflog_synchronizer->create_database_tables();
	}
	update_option( $perflog_option, 'yes' );
	WP_CLI::line(
		(string) wp_json_encode(
			array(
				'woocommerce' => true,
				'before'      => $perflog_before,
			)
		)
	);
	return;
}

if ( 'cleanup' === $perflog_action ) {
	update_option( $perflog_option, 'yes' === ( $args[1] ?? '' ) ? 'yes' : 'no' );
	return;
}

if ( 'compatible' !== $perflog_action ) {
	WP_CLI::error( 'Usage: wp eval-file woocommerce-hpos.php setup|compatible [cart_checkout_blocks]|cleanup <yes|no>' );
}

$perflog_feature = 'cart_checkout_blocks' === ( $args[1] ?? '' ) ? 'cart_checkout_blocks' : 'custom_order_tables';
WP_CLI::line( (string) wp_json_encode( FeaturesUtil::get_compatible_plugins_for_feature( $perflog_feature ) ) );
