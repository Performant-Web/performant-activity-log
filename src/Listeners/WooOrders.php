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
 * its first status change, nothing more. Edits to one order in a request are one event, recorded at
 * shutdown just before the recorder writes. Hooked only when WooCommerce is active.
 */
final class WooOrders {

	/** Statuses of an order nobody has placed yet: saving one is not an edit. */
	private const DRAFTS = array( 'auto-draft', 'draft', 'checkout-draft', 'new' );

	/** Order totals, by WooCommerce property name. */
	private const TOTALS = array( 'discount_total', 'discount_tax', 'shipping_total', 'shipping_tax', 'cart_tax', 'total', 'total_tax' );

	/**
	 * Order saves in progress, innermost last: the order, or null for one that is not an edit.
	 *
	 * @var array<int, \WC_Order|null>
	 */
	private array $saving = array();

	/**
	 * Orders made in this request: later saves are part of making them, not edits.
	 *
	 * @var array<int, true>
	 */
	private array $fresh = array();

	/**
	 * Orders whose creation was recorded and whose first change from pending is still to come: that
	 * change is the save that made the order (an admin's "auto-draft" counts as pending).
	 *
	 * @var array<int, true>
	 */
	private array $created = array();

	/**
	 * Edits waiting for shutdown, by order: its number and the changed fields' names.
	 *
	 * @var array<int, array{number: string, changed: string[]}>
	 */
	private array $edits = array();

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
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		// First: WooCommerce's own handlers may save the order again, which fires its status change.
		add_action( 'woocommerce_new_order', array( $this, 'created' ), -1000, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 10, 4 );
		// Late and early, so props other plugins adjust before the save are seen.
		add_action( 'woocommerce_before_order_object_save', array( $this, 'order_saving' ), 999 );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'order_saved' ), 1 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'item_saving' ), 999 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'item_deleting' ) );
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
		// Before Recorder::flush (priority 10).
		add_action( 'shutdown', array( $this, 'record_edits' ), 1 );
	}

	/**
	 * An order was made (not a draft): recorded only when staff made it, not at a customer's checkout.
	 *
	 * @param mixed $order_id The order.
	 * @param mixed $order    The order.
	 */
	public function created( $order_id, $order = null ): void {
		$this->fresh[ (int) $order_id ] = true;
		if ( self::is_order( $order ) && $this->by_staff() ) {
			$this->created[ $order->get_id() ] = true;
			$this->record( 'created', $order, array( 'status' => $order->get_status( 'edit' ) ) );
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
		if ( $made || ! self::is_order( $order ) || in_array( 'trash', array( $from, $to ), true ) || 'checkout-draft' === $from ) {
			return;
		}
		$this->record(
			'status_changed',
			$order,
			array(
				'from' => $from,
				'to'   => $to,
			)
		);
	}

	/**
	 * An order is about to be saved: its changes are still apart from its stored data.
	 *
	 * @param mixed $order The order.
	 */
	public function order_saving( $order ): void {
		$id = $order instanceof \WC_Order ? $order->get_id() : 0;
		if ( ! self::is_order( $order ) || 0 === $id || isset( $this->fresh[ $id ] ) || in_array( (string) ( $order->get_data()['status'] ?? '' ), self::DRAFTS, true ) ) {
			if ( 0 !== $id ) {
				$this->fresh[ $id ] = true;
			}
			$this->saving[] = null;
			return;
		}
		$this->saving[] = $order;
		$this->edited( $order, self::changed_fields( $order ) );
	}

	/**
	 * An order was saved.
	 *
	 * @param mixed $order The order.
	 */
	public function order_saved( $order ): void {
		if ( null === array_pop( $this->saving ) && $order instanceof \WC_Order && 0 !== $order->get_id() ) {
			$this->fresh[ $order->get_id() ] = true;
		}
	}

	/**
	 * An order item is about to be saved.
	 *
	 * @param mixed $item The item.
	 */
	public function item_saving( $item ): void {
		if ( $item instanceof \WC_Order_Item && ( 0 === $item->get_id() || self::differs( $item->get_data(), $item->get_changes() ) ) ) {
			$this->item_changed( $item->get_order_id() );
		}
	}

	/**
	 * An order item is about to be deleted.
	 *
	 * @param mixed $item_id The item.
	 */
	public function item_deleting( $item_id ): void {
		$this->item_changed( (int) wc_get_order_id_by_order_item_id( (int) $item_id ) );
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
		if ( self::is_order( $order ) && $refund instanceof \WC_Order_Refund ) {
			$this->record(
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
	 * Record each order's edits in this request as one event.
	 */
	public function record_edits(): void {
		$edits       = $this->edits;
		$this->edits = array();
		foreach ( $edits as $id => $edit ) {
			$this->edit_event( $id, $edit );
		}
	}

	/**
	 * Note an order's changed fields, for the event at shutdown (or now, if shutdown has begun).
	 *
	 * @param \WC_Order $order  The order.
	 * @param string[]  $fields The changed fields' names.
	 */
	private function edited( \WC_Order $order, array $fields ): void {
		$id = $order->get_id();
		if ( array() === $fields || 'deleted' === ( $this->last[ $id ] ?? '' ) ) {
			return;
		}
		$changed            = array_merge( $this->edits[ $id ]['changed'] ?? array(), $fields );
		$this->edits[ $id ] = array(
			'number'  => (string) $order->get_order_number(),
			'changed' => array_values( array_unique( $changed ) ),
		);
		if ( did_action( 'shutdown' ) > 0 ) {
			$this->record_edits();
		}
	}

	/**
	 * An item of an order was added, changed or removed. Inside the order's save, it is part of
	 * that save; on its own (the admin's order items box), the order is looked up.
	 *
	 * @param int $order_id The order.
	 */
	private function item_changed( int $order_id ): void {
		if ( $order_id <= 0 || isset( $this->fresh[ $order_id ] ) ) {
			return;
		}
		if ( array() !== $this->saving ) {
			$open = end( $this->saving );
			if ( $open instanceof \WC_Order && $open->get_id() === $order_id ) {
				$this->edited( $open, array( 'items' ) );
			}
			return;
		}
		$order = wc_get_order( $order_id );
		if ( self::is_order( $order ) && ! in_array( $order->get_status( 'edit' ), self::DRAFTS, true ) ) {
			$this->edited( $order, array( 'items' ) );
		}
	}

	/**
	 * Record a trash, restore or delete once, after the order's edits so far.
	 *
	 * @param string $action trashed, restored or deleted.
	 * @param mixed  $order  The order.
	 */
	private function lifecycle( string $action, $order ): void {
		if ( ! self::is_order( $order ) || ( $this->last[ $order->get_id() ] ?? '' ) === $action ) {
			return;
		}
		$id = $order->get_id();
		if ( isset( $this->edits[ $id ] ) ) {
			$this->edit_event( $id, $this->edits[ $id ] );
			unset( $this->edits[ $id ] );
		}
		$this->last[ $id ] = $action;
		$this->record( $action, $order, array() );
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

	/**
	 * The names of the fields an order save changes, among totals, addresses and payment method.
	 *
	 * @param \WC_Order $order The order, not yet saved.
	 * @return string[]
	 */
	private static function changed_fields( \WC_Order $order ): array {
		$changes = $order->get_changes();
		$data    = $order->get_data();
		$fields  = array();
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( (array) ( $changes[ $group ] ?? array() ) as $key => $value ) {
				if ( self::differs( $data[ $group ][ $key ] ?? '', $value ) ) {
					$fields[] = $group . '_' . $key;
				}
			}
		}
		foreach ( array_merge( self::TOTALS, array( 'payment_method' ) ) as $prop ) {
			if ( array_key_exists( $prop, $changes ) && self::differs( $data[ $prop ] ?? '', $changes[ $prop ] ) ) {
				$fields[] = $prop;
			}
		}
		return $fields;
	}

	/**
	 * Whether a value really changed: numbers by value ('10' is '10.00'), arrays entry by entry.
	 *
	 * @param mixed $before The value before.
	 * @param mixed $after  The value now, or for arrays, the changed entries.
	 * @return bool
	 */
	private static function differs( $before, $after ): bool {
		if ( is_array( $after ) ) {
			foreach ( $after as $key => $value ) {
				if ( self::differs( is_array( $before ) ? ( $before[ $key ] ?? null ) : null, $value ) ) {
					return true;
				}
			}
			return false;
		}
		if ( is_numeric( $before ) && is_numeric( $after ) ) {
			return abs( (float) $before - (float) $after ) > 0.000001;
		}
		return maybe_serialize( $before ?? '' ) !== maybe_serialize( $after ?? '' );
	}

	/**
	 * Whether this is a shop order (not a refund, subscription or other order type).
	 *
	 * @param mixed $order The order.
	 * @return bool
	 * @phpstan-assert-if-true \WC_Order $order
	 */
	private static function is_order( $order ): bool {
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type();
	}

	/**
	 * Record an order's edits.
	 *
	 * @param int                                      $id   The order.
	 * @param array{number: string, changed: string[]} $edit Its number and changed fields.
	 */
	private function edit_event( int $id, array $edit ): void {
		self::event( 'edited', $id, $edit['number'], array( 'changed' => $edit['changed'] ) );
	}

	/**
	 * Record an order event.
	 *
	 * @param string               $action The event.
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $data   Its details.
	 */
	private function record( string $action, \WC_Order $order, array $data ): void {
		self::event( $action, $order->get_id(), (string) $order->get_order_number(), $data );
	}

	/**
	 * Pass an order event to the recorder.
	 *
	 * @param string               $action The event.
	 * @param int                  $id     The order.
	 * @param string               $number The order number.
	 * @param array<string, mixed> $data   Its details.
	 */
	private static function event( string $action, int $id, string $number, array $data ): void {
		perflog_record(
			array(
				'type'        => 'woocommerce',
				'action'      => $action,
				'summary'     => self::summary( $action, $number, $data ),
				'object_type' => 'shop_order',
				'object_id'   => $id,
				'data'        => array_merge( array( 'order_number' => $number ), $data ),
			)
		);
	}

	/**
	 * One line for the log.
	 *
	 * @param string               $action The event.
	 * @param string               $number The order number.
	 * @param array<string, mixed> $data   Its details.
	 * @return string
	 */
	private static function summary( string $action, string $number, array $data ): string {
		switch ( $action ) {
			case 'status_changed':
				/* translators: 1: order number, 2: status before, 3: status now. */
				return sprintf( __( 'Order #%1$s status changed from %2$s to %3$s', 'performant-activity-log' ), $number, wc_get_order_status_name( (string) $data['from'] ), wc_get_order_status_name( (string) $data['to'] ) );
			case 'refunded':
				/* translators: 1: order number, 2: amount, 3: currency code. */
				return sprintf( __( 'Order #%1$s refunded: %2$s %3$s', 'performant-activity-log' ), $number, (string) $data['amount'], (string) $data['currency'] );
		}
		$formats = array(
			/* translators: %s: order number. */
			'created'  => __( 'Order #%s created', 'performant-activity-log' ),
			/* translators: %s: order number. */
			'edited'   => __( 'Order #%s edited', 'performant-activity-log' ),
			/* translators: %s: order number. */
			'trashed'  => __( 'Order #%s moved to the trash', 'performant-activity-log' ),
			/* translators: %s: order number. */
			'restored' => __( 'Order #%s restored from the trash', 'performant-activity-log' ),
			/* translators: %s: order number. */
			'deleted'  => __( 'Order #%s deleted permanently', 'performant-activity-log' ),
		);
		return sprintf( $formats[ $action ], $number );
	}
}
