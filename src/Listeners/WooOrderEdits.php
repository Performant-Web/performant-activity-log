<?php
/**
 * WooCommerce order edits: the changed fields of each order saved in a request, as one `edited` event.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Collects the names of the fields order saves change (items, totals, addresses, payment method;
 * never their values, P7) and records one `edited` event per order at shutdown, just before the
 * recorder writes. Saves that make an order (a checkout, a draft, an order made in this request)
 * are not edits. `WooOrders` creates and hooks it, and tells it of new, trashed and deleted orders.
 */
final class WooOrderEdits {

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
	 * Orders made (or deleted) in this request: later saves are not edits.
	 *
	 * @var array<int, true>
	 */
	private array $fresh = array();

	/**
	 * Edits waiting for shutdown, by order: its number and the changed fields' names.
	 *
	 * @var array<int, array{number: string, changed: string[]}>
	 */
	private array $edits = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		// Late and early, so props other plugins adjust before the save are seen.
		add_action( 'woocommerce_before_order_object_save', array( $this, 'order_saving' ), 999 );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'order_saved' ), 1 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'item_saving' ), 999 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'item_deleting' ) );
		// Before Recorder::flush (priority 10).
		add_action( 'shutdown', array( $this, 'record_edits' ), 1 );
	}

	/**
	 * An order was made in this request: its later saves are part of making it.
	 *
	 * @param int $order_id The order.
	 */
	public function made( int $order_id ): void {
		$this->fresh[ $order_id ] = true;
	}

	/**
	 * An order is about to be trashed, restored or deleted: record its edits so far first. A deleted
	 * order's later saves are not edits.
	 *
	 * @param int  $order_id The order.
	 * @param bool $deleted  Whether it is being deleted for good.
	 */
	public function settle( int $order_id, bool $deleted ): void {
		if ( isset( $this->edits[ $order_id ] ) ) {
			$this->edit_event( $order_id, $this->edits[ $order_id ] );
			unset( $this->edits[ $order_id ] );
		}
		if ( $deleted ) {
			$this->made( $order_id );
		}
	}

	/**
	 * An order is about to be saved: its changes are still apart from its stored data.
	 *
	 * @param mixed $order The order.
	 */
	public function order_saving( $order ): void {
		$id = $order instanceof \WC_Order ? $order->get_id() : 0;
		if ( ! WooOrderEvent::is_order( $order ) || 0 === $id || isset( $this->fresh[ $id ] ) || in_array( (string) ( $order->get_data()['status'] ?? '' ), self::DRAFTS, true ) ) {
			if ( 0 !== $id ) {
				$this->made( $id );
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
			$this->made( $order->get_id() );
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
		if ( array() === $fields ) {
			return;
		}
		$id                 = $order->get_id();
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
		if ( WooOrderEvent::is_order( $order ) && ! in_array( $order->get_status( 'edit' ), self::DRAFTS, true ) ) {
			$this->edited( $order, array( 'items' ) );
		}
	}

	/**
	 * Record an order's edits.
	 *
	 * @param int                                      $id   The order.
	 * @param array{number: string, changed: string[]} $edit Its number and changed fields.
	 */
	private function edit_event( int $id, array $edit ): void {
		WooOrderEvent::send( 'edited', $id, $edit['number'], array( 'changed' => $edit['changed'] ) );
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
}
