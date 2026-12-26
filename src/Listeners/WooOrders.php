<?php
/**
 * WooCommerce orders: status changes, orders made in the admin or over REST/WP-CLI, edits, refunds,
 * trash, restore and deletion, as `woocommerce` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Turns WooCommerce's order hooks into events (F1), the same on HPOS and on the posts storage: only
 * order hooks and `WC_Order` methods, never a posts query. No customer detail is kept (P7): the order
 * number, statuses, amounts, currency and the names of changed fields only. A customer's checkout is
 * its first status change, nothing more. Edits are `WooOrderEdits`', which this creates and hooks.
 * Hooked only when WooCommerce is active.
 */
final class WooOrders {

	/**
	 * The edits to orders in this request.
	 *
	 * @var WooOrderEdits
	 */
	private WooOrderEdits $edits;

	/**
	 * Start with no edits.
	 */
	public function __construct() {
		$this->edits = new WooOrderEdits();
	}

	/**
	 * Orders whose creation was recorded and whose first change from pending is still to come: that
	 * change is the save that made the order (an admin's "auto-draft" counts as pending).
	 *
	 * @var array<int, true>
	 */
	private array $created = array();

	/**
	 * The last trash, restore or delete recorded, by order, so two hooks for one change record it once.
	 *
	 * @var array<int, string>
	 */
	private array $last = array();

	/**
	 * REST routes being served, innermost last.
	 *
	 * @var string[]
	 */
	private array $routes = array();

	/**
	 * The order whose stock is being reduced, restored or adjusted, if any.
	 *
	 * @var \WC_Order|null
	 */
	private ?\WC_Order $stock_order = null;

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		// Stock work on an order: noted before WooCommerce starts, dropped when it ends or declines.
		foreach ( array( 'woocommerce_can_reduce_order_stock', 'woocommerce_can_restore_order_stock' ) as $filter ) {
			add_filter( $filter, array( $this, 'stock_starting' ), -1000, 2 );
			add_filter( $filter, array( $this, 'stock_allowed' ), 1000 );
		}
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'stock_done' ), 1000 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'stock_done' ), 1000 );
		add_action( 'woocommerce_before_save_order_item', array( $this, 'item_saving' ), -1000 );
		add_action( 'woocommerce_before_save_order_item', array( $this, 'stock_done' ), 1000 );
		add_action( 'woocommerce_create_refund', array( $this, 'refund_creating' ), -1000 );
		add_action( 'woocommerce_order_refunded', array( $this, 'stock_done' ), -1000 );
		// First: WooCommerce's own handlers may save the order again, which fires its status change.
		add_action( 'woocommerce_new_order', array( $this, 'created' ), -1000, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'refunded' ), 10, 2 );
		add_action( 'woocommerce_before_trash_order', array( $this, 'trashed' ), 10, 2 );
		add_action( 'woocommerce_untrash_order', array( $this, 'restored' ) );
		add_action( 'woocommerce_before_delete_order', array( $this, 'deleted' ), 10, 2 );
		// Posts storage: its orders list trashes, restores and deletes an order's post directly.
		add_action( 'wp_trash_post', array( $this, 'post_trashed' ) );
		add_action( 'untrashed_post', array( $this, 'post_restored' ) );
		add_action( 'before_delete_post', array( $this, 'post_deleted' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'rest_started' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'rest_ended' ) );
		$this->edits->hook();
	}

	/**
	 * An order was made (not a draft): recorded only when staff made it, not at a customer's checkout.
	 *
	 * @param mixed $order_id The order.
	 * @param mixed $order    The order.
	 */
	public function created( $order_id, $order = null ): void {
		$this->edits->made( (int) $order_id );
		if ( WooOrderEvent::is_order( $order ) && $this->by_staff() ) {
			$this->created[ $order->get_id() ] = true;
			WooOrderEvent::record( 'created', $order, array( 'status' => $order->get_status( 'edit' ) ) );
		}
	}

	/**
	 * An order's status changed. Trashing and restoring are their own events, and a checkout draft
	 * becoming pending is the customer still checking out.
	 *
	 * @param mixed $order_id The order.
	 * @param mixed $from     The status before.
	 * @param mixed $to       The status now.
	 * @param mixed $order    The order.
	 */
	public function status_changed( $order_id, $from, $to, $order = null ): void {
		$from = (string) $from;
		$to   = (string) $to;
		$made = 'pending' === $from && isset( $this->created[ (int) $order_id ] );
		unset( $this->created[ (int) $order_id ] );
		if ( $made || ! WooOrderEvent::is_order( $order ) || in_array( 'trash', array( $from, $to ), true ) || 'checkout-draft' === $from ) {
			return;
		}
		WooOrderEvent::record(
			'status_changed',
			$order,
			array(
				'from' => $from,
				'to'   => $to,
			)
		);
	}

	/**
	 * An order was refunded, in part or in full. The reason is free text and is not kept.
	 *
	 * @param mixed $order_id  The order.
	 * @param mixed $refund_id The refund.
	 */
	public function refunded( $order_id, $refund_id ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( WooOrderEvent::is_order( $order ) && $refund instanceof \WC_Order_Refund ) {
			WooOrderEvent::record(
				'refunded',
				$order,
				array(
					'amount'   => (string) $refund->get_amount(),
					'currency' => $refund->get_currency(),
				)
			);
		}
	}

	/**
	 * An order is about to be moved to the trash.
	 *
	 * @param mixed $order_id The order.
	 * @param mixed $order    The order.
	 */
	public function trashed( $order_id, $order = null ): void {
		$this->lifecycle( 'trashed', $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id ) );
	}

	/**
	 * An order is about to be restored from the trash.
	 *
	 * @param mixed $order_id The order.
	 */
	public function restored( $order_id ): void {
		$this->lifecycle( 'restored', wc_get_order( (int) $order_id ) );
	}

	/**
	 * An order is about to be deleted for good.
	 *
	 * @param mixed $order_id The order.
	 * @param mixed $order    The order.
	 */
	public function deleted( $order_id, $order = null ): void {
		$this->lifecycle( 'deleted', $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id ) );
	}

	/**
	 * A post is about to be trashed: an order's, on the posts storage.
	 *
	 * @param mixed $post_id The post.
	 */
	public function post_trashed( $post_id ): void {
		$this->by_post( 'trashed', (int) $post_id );
	}

	/**
	 * A post was restored from the trash.
	 *
	 * @param mixed $post_id The post.
	 */
	public function post_restored( $post_id ): void {
		$this->by_post( 'restored', (int) $post_id );
	}

	/**
	 * A post is about to be deleted for good.
	 *
	 * @param mixed $post_id The post.
	 */
	public function post_deleted( $post_id ): void {
		$this->by_post( 'deleted', (int) $post_id );
	}

	/**
	 * The number of the order whose stock work is under way, if it has a line for this product or
	 * variation, else '' (read-only, for `WooStock`). The line check keeps a stock-work note that
	 * WooCommerce never closed from being put on an unrelated change.
	 *
	 * @param int $product_id The product or variation whose stock changed.
	 * @return string
	 */
	public function stock_order_for( int $product_id ): string {
		if ( null === $this->stock_order ) {
			return '';
		}
		foreach ( $this->stock_order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && in_array( $product_id, array( $item->get_product_id(), $item->get_variation_id() ), true ) ) {
				return (string) $this->stock_order->get_order_number();
			}
		}
		return '';
	}

	/**
	 * The route of the REST request being served, or '' (read-only, for `WooStock`).
	 *
	 * @return string
	 */
	public function route(): string {
		return (string) end( $this->routes );
	}

	/**
	 * WooCommerce is about to reduce or restore an order's stock (a filter: the value passes through).
	 *
	 * @param mixed $can   Whether it may.
	 * @param mixed $order The order.
	 * @return mixed $can, unchanged.
	 */
	public function stock_starting( $can, $order = null ) {
		$this->stock_order = $order instanceof \WC_Order ? $order : null;
		return $can;
	}

	/**
	 * Another plugin said no: no stock work follows.
	 *
	 * @param mixed $can Whether it may.
	 * @return mixed $can, unchanged.
	 */
	public function stock_allowed( $can ) {
		if ( ! $can ) {
			$this->stock_order = null;
		}
		return $can;
	}

	/**
	 * An order item is about to be saved: WooCommerce may adjust its product's stock.
	 *
	 * @param mixed $item The item.
	 */
	public function item_saving( $item ): void {
		$order             = $item instanceof \WC_Order_Item ? wc_get_order( $item->get_order_id() ) : null;
		$this->stock_order = $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * A refund is being made: its items may be restocked.
	 *
	 * @param mixed $refund The refund.
	 */
	public function refund_creating( $refund ): void {
		$order             = $refund instanceof \WC_Order_Refund ? wc_get_order( $refund->get_parent_id() ) : null;
		$this->stock_order = $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * The stock work on an order is over.
	 */
	public function stock_done(): void {
		$this->stock_order = null;
	}

	/**
	 * A REST request's callback is about to run: note its route.
	 *
	 * @param mixed $response The response so far.
	 * @param mixed $handler  The route's handler.
	 * @param mixed $request  The request.
	 * @return mixed The response, unchanged.
	 */
	public function rest_started( $response, $handler = null, $request = null ) {
		$this->routes[] = $request instanceof \WP_REST_Request ? $request->get_route() : '';
		return $response;
	}

	/**
	 * A REST request's callback has run.
	 *
	 * @param mixed $response The response.
	 * @return mixed The response, unchanged.
	 */
	public function rest_ended( $response ) {
		array_pop( $this->routes );
		return $response;
	}

	/**
	 * Record a trash, restore or delete once, after the order's edits so far.
	 *
	 * @param string $action trashed, restored or deleted.
	 * @param mixed  $order  The order.
	 */
	private function lifecycle( string $action, $order ): void {
		if ( ! WooOrderEvent::is_order( $order ) || ( $this->last[ $order->get_id() ] ?? '' ) === $action ) {
			return;
		}
		$id = $order->get_id();
		$this->edits->settle( $id, 'deleted' === $action );
		$this->last[ $id ] = $action;
		WooOrderEvent::record( $action, $order, array() );
	}

	/**
	 * On the posts storage only, an order's post trashed, restored or deleted outside WooCommerce's
	 * order methods. With HPOS, the posts are placeholders or copies, and the order hooks say it all.
	 *
	 * @param string $action trashed, restored or deleted.
	 * @param int    $id     The post.
	 */
	private function by_post( string $action, int $id ): void {
		if ( 'shop_order' === get_post_type( $id ) && ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->lifecycle( $action, wc_get_order( $id ) );
		}
	}

	/**
	 * Whether this request is staff making an order: WP-CLI, an admin screen, or REST other than the
	 * Store API (which is the customer's cart and checkout).
	 *
	 * @return bool
	 */
	private function by_staff(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( array() !== $this->routes ) {
			return 0 !== strpos( (string) end( $this->routes ), '/wc/store' );
		}
		return is_admin() && ! wp_doing_ajax();
	}
}
