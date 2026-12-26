<?php
/**
 * WooCommerce stock: who or what changed a product's stock quantity, and through which order or screen.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WooCommerce's stock hooks into `woocommerce` / `stock_changed` events (F20). The quantity
 * before is read just before the change (WooCommerce's hooks give only the product afterwards).
 * A product save that changes the stock records this as well as `WooProducts`' `edited`. Nothing is
 * recorded for a change of 0, a product that does not manage stock, or a quantity that was not set
 * before. No customer detail is kept (P7). Hooked only when WooCommerce is active.
 */
final class WooStock {

	/**
	 * The orders listener, which knows which order is changing stock.
	 *
	 * @var WooOrders
	 */
	private WooOrders $orders;

	/**
	 * The quantity before a change that has started, by product or variation ID.
	 *
	 * @var array<int, int|float>
	 */
	private array $before = array();

	/**
	 * Keep the orders listener.
	 *
	 * @param WooOrders $orders The orders listener.
	 */
	public function __construct( WooOrders $orders ) {
		$this->orders = $orders;
	}

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'woocommerce_product_before_set_stock', array( $this, 'starting' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( $this, 'starting' ) );
		// A product save sets its stock without those hooks; it changes the quantity in its saved props.
		add_action( 'woocommerce_before_product_object_save', array( $this, 'saving' ), 998 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'changed' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'changed' ) );
	}

	/**
	 * Stock is about to be set: note the quantity now.
	 *
	 * @param mixed $product The product or variation.
	 */
	public function starting( $product ): void {
		$quantity = $product instanceof \WC_Product && $product->managing_stock() ? $product->get_stock_quantity( 'edit' ) : null;
		if ( $product instanceof \WC_Product && null !== $quantity ) {
			$this->before[ $product->get_id() ] = $quantity;
		}
	}

	/**
	 * A product is about to be saved: if its stock quantity changes, note the one stored.
	 *
	 * @param mixed $product The product.
	 */
	public function saving( $product ): void {
		if ( $product instanceof \WC_Product && 0 !== $product->get_id() && array_key_exists( 'stock_quantity', $product->get_changes() ) ) {
			$old = $product->get_data()['stock_quantity'] ?? null;
			if ( null === $old ) {
				unset( $this->before[ $product->get_id() ] );
			} else {
				$this->before[ $product->get_id() ] = $old;
			}
		}
	}

	/**
	 * Stock was set: record it.
	 *
	 * @param mixed $product The product or variation.
	 */
	public function changed( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$id = $product->get_id();
		if ( ! isset( $this->before[ $id ] ) ) {
			return;
		}
		$old = wc_stock_amount( $this->before[ $id ] );
		unset( $this->before[ $id ] );
		$new = wc_stock_amount( $product->get_stock_quantity( 'edit' ) );
		if ( ! $product->managing_stock() || $new === $old ) {
			return;
		}
		$number = $this->orders->stock_order_for( $id );
		$source = $this->source( '' !== $number );
		$data   = array(
			'old'    => $old,
			'new'    => $new,
			'change' => $new - $old,
			'source' => $source,
		);
		if ( 'order' === $source ) {
			$data['order_number'] = $number;
		}
		if ( $product->is_type( 'variation' ) ) {
			$data['parent_id'] = $product->get_parent_id();
		}
		perflog_record(
			array(
				'type'        => 'woocommerce',
				'action'      => 'stock_changed',
				'summary'     => self::summary( $product->get_name(), $old, $new, $data['order_number'] ?? '' ),
				'object_type' => 'product',
				'object_id'   => $id,
				'data'        => $data,
			)
		);
	}

	/**
	 * The one line for the log.
	 *
	 * @param string    $name   The product's name.
	 * @param int|float $before The quantity before.
	 * @param int|float $after  The quantity after.
	 * @param string    $order  The order number, or ''.
	 * @return string
	 */
	private static function summary( string $name, $before, $after, string $order ): string {
		if ( '' !== $order ) {
			/* translators: 1: product name, 2: stock before, 3: stock after, 4: order number. */
			return sprintf( __( 'Stock of %1$s: %2$s → %3$s (order #%4$s)', 'performant-activity-log' ), $name, $before, $after, $order );
		}
		/* translators: 1: product name, 2: stock before, 3: stock after. */
		return sprintf( __( 'Stock of %1$s: %2$s → %3$s', 'performant-activity-log' ), $name, $before, $after );
	}

	/**
	 * What made this change, first match wins. Reads only request data already in memory.
	 *
	 * @param bool $by_order Whether an order is changing the stock.
	 * @return string order, wp_cli, import, rest, quick_edit, bulk_edit, product_edit or other.
	 */
	private function source( bool $by_order ): string {
		global $pagenow;
		$route = $this->orders->route();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- only classifies the request; nothing is done with its values.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$bulk   = isset( $_REQUEST['bulk_edit'] );
		// phpcs:enable
		if ( $by_order ) {
			return 'order';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp_cli';
		}
		if ( wp_doing_ajax() && 'woocommerce_do_ajax_product_import' === $action ) {
			return 'import';
		}
		if ( '' !== $route && 0 !== strpos( $route, '/wc/store' ) ) {
			return 'rest';
		}
		if ( wp_doing_ajax() && 'inline-save' === $action ) {
			return 'quick_edit';
		}
		if ( is_admin() && $bulk ) {
			return 'bulk_edit';
		}
		if ( 'post.php' === $pagenow && 'editpost' === $action ) {
			return 'product_edit';
		}
		return 'other';
	}
}
