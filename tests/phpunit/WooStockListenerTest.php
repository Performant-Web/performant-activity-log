<?php
/**
 * Listeners\WooStock: stock changes and their source (F20). Runs when the site has WooCommerce
 * (bin/dev up with WOOCOMMERCE=on); skips without it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\WooStock.
 */
class WooStockListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: start the dev stack with WOOCOMMERCE=on to run these tests.' );
		}
		$this->without_setting_events();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();
	}

	public function tear_down() {
		unset( $_REQUEST['action'], $_REQUEST['bulk_edit'], $GLOBALS['pagenow'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Both order storages.
	 *
	 * @return array<string, array{bool}>
	 */
	public function storages(): array {
		return array(
			'HPOS'   => array( true ),
			'legacy' => array( false ),
		);
	}

	/**
	 * An order reducing stock, then its cancellation restoring it.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_an_order_reduces_and_restores_stock_with_its_number( bool $hpos ) {
		$this->use_hpos( $hpos );
		$product = $this->product( 12 );
		$order   = new \WC_Order();
		$order->set_billing_email( 'zq-buyer@example.net' );
		$order->set_billing_first_name( 'Zebulon' );
		$order->add_product( $product, 3 );
		$order->save();
		$this->forget_buffer();

		wc_reduce_stock_levels( $order->get_id() );
		$rows = $this->stock_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Stock of Widget: 12 → 9 (order #' . $order->get_order_number() . ')', $rows[0]['summary'] );
		$this->assertSame( (string) $product->get_id(), (string) $rows[0]['object_id'] );
		$this->assertSame( 'product', $rows[0]['object_type'] );
		$this->assertSame( 12, $rows[0]['data']['old'] );
		$this->assertSame( 9, $rows[0]['data']['new'] );
		$this->assertSame( -3, $rows[0]['data']['change'] );
		$this->assertSame( 'order', $rows[0]['data']['source'] );
		$this->assertSame( (string) $order->get_order_number(), (string) $rows[0]['data']['order_number'] );
		$this->assertStringNotContainsString( 'zq-buyer', wp_json_encode( $rows ) );
		$this->assertStringNotContainsString( 'Zebulon', wp_json_encode( $rows ) );

		wc_increase_stock_levels( $order->get_id() );
		$rows = $this->stock_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'order', $rows[0]['data']['source'] );
		$this->assertSame( 3, $rows[0]['data']['change'] );
	}

	public function test_quick_edit_rest_wp_cli_and_a_direct_call_each_have_their_source() {
		$product = $this->product( 12 );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'inline-save';
		$product->set_stock_quantity( 20 );
		$product->save();
		$rows = $this->stock_rows();
		$this->assertSame( 'quick_edit', $rows[0]['data']['source'] );
		$this->assertSame( 'Stock of Widget: 12 → 20', $rows[0]['summary'] );
		$this->assertArrayNotHasKey( 'order_number', $rows[0]['data'] );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_REQUEST['action'] );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_body_params( array( 'stock_quantity' => 25 ) );
		rest_do_request( $request );
		$this->assertSame( 'rest', $this->stock_rows()[0]['data']['source'] );

		wc_update_product_stock( $product->get_id(), 30 );
		$this->assertSame( 'other', $this->stock_rows()[0]['data']['source'] );
	}

	/**
	 * WP_CLI is a constant that would stay defined for every later test, so this runs apart.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_under_wp_cli_the_source_is_wp_cli() {
		$product = $this->product( 12 );
		define( 'WP_CLI', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- the constant WP-CLI itself defines.
		wc_update_product_stock( $product->get_id(), 31 );
		$this->assertSame( 'wp_cli', $this->stock_rows()[0]['data']['source'] );
	}

	public function test_a_product_edit_records_the_stock_change_and_the_edited_event() {
		$product            = $this->product( 12 );
		$GLOBALS['pagenow'] = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the screen a product save comes from.
		$_REQUEST['action'] = 'editpost';
		$product->set_stock_quantity( 7 );
		$product->set_regular_price( '9' );
		$product->save();
		$rows = $this->flushed_rows();

		$this->assertContains( 'edited', array_column( $rows, 'action' ) );
		$stock = $this->stock_rows();
		$this->assertSame( array(), $stock, 'The buffer was written by the first read.' );
		$this->assertContains( 'stock_changed', array_column( $rows, 'action' ) );
		$row = $rows[ array_search( 'stock_changed', array_column( $rows, 'action' ), true ) ];
		$this->assertSame( 'product_edit', $row['data']['source'] );
		$this->assertSame( -5, $row['data']['change'] );
	}

	public function test_a_variation_has_its_own_id_and_its_parent() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 4 );
		$variation->save();
		$this->forget_buffer();

		wc_update_product_stock( $variation->get_id(), 6 );
		$rows = $this->stock_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $variation->get_id(), (string) $rows[0]['object_id'] );
		$this->assertSame( $parent->get_id(), $rows[0]['data']['parent_id'] );
		$this->assertSame( 2, $rows[0]['data']['change'] );
	}

	public function test_no_change_and_unmanaged_stock_record_nothing() {
		$product = $this->product( 12 );
		wc_update_product_stock( $product->get_id(), 12 );
		$this->assertSame( array(), $this->stock_rows() );

		$plain = new \WC_Product_Simple();
		$plain->set_name( 'Unmanaged' );
		$plain->save();
		$this->forget_buffer();
		wc_update_product_stock( $plain->get_id(), 5 );
		$this->assertSame( array(), $this->stock_rows() );
	}

	/**
	 * A managed-stock product.
	 *
	 * @param int $stock Its stock.
	 * @return \WC_Product_Simple
	 */
	private function product( int $stock ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '5' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->save();
		$this->forget_buffer();
		return $product;
	}

	/**
	 * Write the buffer and read back the stock events, newest first; the table is emptied after.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function stock_rows(): array {
		$rows = array_values(
			array_filter(
				$this->flushed_rows(),
				static fn( array $row ): bool => 'stock_changed' === $row['action']
			)
		);
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . \Performant\ActivityLog\Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return $rows;
	}

	/**
	 * Use the order tables, or the posts storage.
	 *
	 * @param bool $hpos Whether orders use HPOS.
	 */
	private function use_hpos( bool $hpos ): void {
		if ( $hpos ) {
			$synchronizer = wc_get_container()->get( DataSynchronizer::class );
			if ( ! $synchronizer->check_orders_table_exists() ) {
				$synchronizer->create_database_tables();
			}
		}
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $hpos ? static fn() => 'yes' : static fn() => 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', static fn() => 'no' );
	}
}
