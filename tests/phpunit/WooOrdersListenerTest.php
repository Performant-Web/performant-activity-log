<?php
/**
 * Listeners\WooOrders: WooCommerce orders (F1; issue #26), on HPOS and on the legacy posts storage.
 * Runs when the site has WooCommerce (bin/dev up with WOOCOMMERCE=on); skips without it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Performant\ActivityLog\Listeners\WooOrderEdits;
use Performant\ActivityLog\Listeners\WooOrders;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\WooOrders, WooOrderEdits and WooOrderEvent.
 */
class WooOrdersListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: start the dev stack with WOOCOMMERCE=on to run these tests.' );
		}
		$this->without_setting_events();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();
	}

	/**
	 * Both storages.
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
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_a_status_change_is_one_event_with_both_statuses( bool $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->order();
		$order->update_status( 'completed' );
		$rows = $this->rows();

		$this->assertCount( 1, $rows );
		$this->assertSame(
			array( 'woocommerce', 'status_changed', 'shop_order', (string) $order->get_id() ),
			array( $rows[0]['type'], $rows[0]['action'], $rows[0]['object_type'], $rows[0]['object_id'] )
		);
		$this->assertSame( 'Order #' . $order->get_order_number() . ' status changed from Processing to Completed', $rows[0]['summary'] );
		$this->assertSame( 'processing', $rows[0]['data']['from'] );
		$this->assertSame( 'completed', $rows[0]['data']['to'] );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_a_checkout_is_its_first_status_change_only( bool $hpos ) {
		$this->use_hpos( $hpos );
		// A customer's checkout: the order is made as pending, then the payment completes it.
		$order = $this->order( 'pending', false );
		$order->payment_complete( 'txn-1' );
		$rows = $this->rows();

		$this->assertSame( array( 'status_changed' ), array_column( $rows, 'action' ) );
		$this->assertSame( array( 'pending', wc_get_order( $order->get_id() )->get_status() ), array( $rows[0]['data']['from'], $rows[0]['data']['to'] ) );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_an_order_made_in_the_admin_is_one_created_event( bool $hpos ) {
		$this->use_hpos( $hpos );
		set_current_screen( 'woocommerce_page_wc-orders' );
		$order = $this->order( 'processing', false );
		$rows  = $this->rows();

		$this->assertSame( array( 'created' ), array_column( $rows, 'action' ), (string) wp_json_encode( $rows ) );
		$this->assertSame( 'Order #' . $order->get_order_number() . ' created', $rows[0]['summary'] );
		$this->assertSame( 'processing', $rows[0]['data']['status'] );
	}

	public function test_an_order_made_over_rest_is_created_and_one_over_the_store_api_is_not() {
		// The test site's roles may lack WooCommerce's capabilities: who may use the API is not the point here.
		add_filter( 'woocommerce_rest_check_permissions', '__return_true' );
		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( array( 'status' => 'processing' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );

		$rows = $this->rows();
		$this->assertSame( array( 'created' ), array_column( $rows, 'action' ) );
		$this->assertSame( (string) $response->get_data()['id'], $rows[0]['object_id'] );

		// Any order saved while a Store API (checkout) request runs is the customer's.
		$order = null;
		$saves = static function () use ( &$order ) {
			$order = wc_create_order( array( 'status' => 'processing' ) );
			return new \WP_Error( 'perflog_test', 'Callbacks skipped.' );
		};
		add_filter( 'rest_request_before_callbacks', $saves, 20 );
		rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		remove_filter( 'rest_request_before_callbacks', $saves, 20 );
		$this->assertInstanceOf( \WC_Order::class, $order );
		// The customer's checkout shows as its first status change, not as made by staff.
		$this->assertSame( array( 'status_changed' ), array_column( $this->rows(), 'action' ) );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_edits_in_one_request_are_one_event_with_field_names_only( bool $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->order();
		$order->set_billing_city( 'Elsewhere' );
		$order->set_shipping_postcode( '99999' );
		$order->save();
		$order->set_payment_method( 'cod' );
		$order->add_product( $this->product(), 3 );
		$order->calculate_totals();
		$rows = $this->rows();

		$this->assertSame( array( 'edited' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'Order #' . $order->get_order_number() . ' edited', $rows[0]['summary'] );
		$this->assertEqualsCanonicalizing(
			array( 'billing_city', 'shipping_postcode', 'payment_method', 'items', 'total' ),
			$rows[0]['data']['changed']
		);
		$this->assertStringNotContainsString( 'Elsewhere', wp_json_encode( $rows ) );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_a_save_that_changes_nothing_records_nothing( bool $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->order();
		$order->set_billing_city( $order->get_billing_city() );
		$order->set_total( '10.00' );
		$order->save();

		$this->assertSame( array(), $this->rows() );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_a_refund_records_amount_and_currency_without_the_reason( bool $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->order();
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '4.50',
				'reason'   => 'Refund reason text',
			)
		);
		$rows = $this->rows();

		$this->assertSame( array( 'refunded' ), array_column( $rows, 'action' ) );
		$this->assertSame( '4.50', $rows[0]['data']['amount'] );
		$this->assertSame( 'EUR', $rows[0]['data']['currency'] );
		$this->assertSame( 'Order #' . $order->get_order_number() . ' refunded: 4.50 EUR', $rows[0]['summary'] );
		$this->assertStringNotContainsString( 'Refund reason text', wp_json_encode( $rows ) );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_trash_restore_and_delete_are_one_event_each( bool $hpos ) {
		$this->use_hpos( $hpos );
		$order  = $this->order();
		$id     = $order->get_id();
		$number = $order->get_order_number();
		$order->delete();
		wc_get_order( $id )->untrash();
		wc_get_order( $id )->delete( true );
		$rows = array_reverse( $this->rows() );

		$this->assertSame(
			array(
				array( 'trashed', "Order #{$number} moved to the trash" ),
				array( 'restored', "Order #{$number} restored from the trash" ),
				array( 'deleted', "Order #{$number} deleted permanently" ),
			),
			array_map( static fn( array $row ): array => array( $row['action'], $row['summary'] ), $rows )
		);
	}

	public function test_on_legacy_storage_the_orders_list_trashing_the_post_is_recorded() {
		$this->use_hpos( false );
		$order = $this->order();
		$id    = $order->get_id();
		wp_trash_post( $id );
		wp_untrash_post( $id );
		wp_delete_post( $id, true );

		$this->assertSame( array( 'trashed', 'restored', 'deleted' ), array_reverse( array_column( $this->rows(), 'action' ) ) );
	}

	/**
	 * On HPOS and on the posts storage.
	 *
	 * @dataProvider storages
	 * @param bool $hpos Whether orders use HPOS.
	 */
	public function test_no_customer_detail_is_kept_anywhere( bool $hpos ) {
		$this->use_hpos( $hpos );
		set_current_screen( 'woocommerce_page_wc-orders' );
		$order = $this->order( 'processing', false );
		set_current_screen( 'front' );
		self::new_request();
		$order->set_billing_first_name( 'Zebulonchanged' );
		$order->set_shipping_address_1( '77 Changed Street' );
		$order->save();
		$order->update_status( 'completed' );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '1',
			)
		);
		$order->delete();
		$rows = $this->rows();

		$this->assertCount( 5, $rows );
		$text = wp_json_encode( array_map( static fn( array $row ): array => array( $row['summary'], $row['data'] ), $rows ) );
		foreach ( array( 'Zebulon', 'Quixotic', 'zq-buyer@example.net', '5550199', '12 Unlikely Lane', 'Shipville', 'Zebulonchanged', '77 Changed Street' ) as $detail ) {
			$this->assertStringNotContainsString( $detail, $text );
		}
	}

	public function test_a_status_change_by_cron_is_by_cron() {
		$order = $this->order( 'on-hold' );
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		$order->update_status( 'cancelled' );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$rows = $this->rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Cron', $rows[0]['user_label'] );
	}

	/**
	 * Use the order tables (HPOS) or the posts table for orders made from here on.
	 *
	 * @param bool $hpos Whether to use HPOS.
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

	/**
	 * An order with distinctive customer details, totalling 10 EUR, and (by default) an empty buffer.
	 *
	 * @param string $status The order's status.
	 * @param bool   $forget Whether to forget the events its creation buffered.
	 * @return \WC_Order
	 */
	private function order( string $status = 'processing', bool $forget = true ): \WC_Order {
		$order = new \WC_Order();
		$order->set_currency( 'EUR' );
		$order->set_billing_first_name( 'Zebulon' );
		$order->set_billing_last_name( 'Quixotic' );
		$order->set_billing_email( 'zq-buyer@example.net' );
		$order->set_billing_phone( '5550199' );
		$order->set_billing_address_1( '12 Unlikely Lane' );
		$order->set_shipping_city( 'Shipville' );
		$order->set_payment_method( 'bacs' );
		$order->set_total( '10' );
		$order->set_status( $status );
		$order->save();
		if ( $forget ) {
			$this->rows();
			self::new_request();
		}
		return wc_get_order( $order->get_id() );
	}

	/**
	 * A simple product priced 5, its events forgotten.
	 *
	 * @return \WC_Product_Simple
	 */
	private function product(): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Order item' );
		$product->set_regular_price( '5' );
		$product->save();
		$this->forget_buffer();
		return $product;
	}

	/**
	 * Record the edits waiting for shutdown, write the buffer, and read back the order events,
	 * newest first. The table is emptied after, so the next call reads only what follows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		self::edits()->record_edits();
		$rows = array_values(
			array_filter(
				$this->flushed_rows(),
				static fn( array $row ): bool => 'shop_order' === $row['object_type']
			)
		);
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . \Performant\ActivityLog\Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return $rows;
	}

	/**
	 * Forget what the listener knows of this request, as a new request would.
	 */
	private static function new_request(): void {
		$state = array(
			array( WooOrders::class, 'created', self::hooked( 'woocommerce_order_status_changed', WooOrders::class ) ),
			array( WooOrders::class, 'last', self::hooked( 'woocommerce_order_status_changed', WooOrders::class ) ),
			array( WooOrderEdits::class, 'fresh', self::edits() ),
		);
		foreach ( $state as list( $class, $name, $instance ) ) {
			$property = perflog_accessible( new \ReflectionProperty( $class, $name ) );
			if ( PHP_VERSION_ID < 80100 ) {
				// PHP 8.0 needs it; since 8.1 it does nothing, and 8.5 deprecates it.
				$property->setAccessible( true );
			}
			$property->setValue( $instance, array() );
		}
	}

	/**
	 * The order edits Plugin::boot() hooked up.
	 *
	 * @return WooOrderEdits
	 */
	private static function edits(): WooOrderEdits {
		$edits = self::hooked( 'woocommerce_before_order_object_save', WooOrderEdits::class );
		assert( $edits instanceof WooOrderEdits );
		return $edits;
	}

	/**
	 * The object of a class Plugin::boot() hooked on a hook.
	 *
	 * @param string $hook The hook.
	 * @param string $type The class.
	 * @return object
	 * @throws \RuntimeException When it is not hooked.
	 */
	private static function hooked( string $hook, string $type ): object {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof $type ) {
					return $callback['function'][0];
				}
			}
		}
		throw new \RuntimeException( 'A listener is not hooked.' );
	}
}
