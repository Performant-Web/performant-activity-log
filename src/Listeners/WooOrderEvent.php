<?php
/**
 * One WooCommerce order event: its summary line and data, passed to the recorder.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Builds the `woocommerce` events `WooOrders` and `WooOrderEdits` record (object `shop_order`).
 * Stateless. The summary and data hold the order number, never a customer detail (P7).
 */
final class WooOrderEvent {

	/**
	 * Whether this is a shop order (not a refund, subscription or other order type).
	 *
	 * @param mixed $order The order.
	 * @return bool
	 * @phpstan-assert-if-true \WC_Order $order
	 */
	public static function is_order( $order ): bool {
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type();
	}

	/**
	 * Record an order event.
	 *
	 * @param string               $action The event.
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $data   Its details.
	 */
	public static function record( string $action, \WC_Order $order, array $data ): void {
		self::send( $action, $order->get_id(), (string) $order->get_order_number(), $data );
	}

	/**
	 * Pass an order event to the recorder.
	 *
	 * @param string               $action The event.
	 * @param int                  $id     The order.
	 * @param string               $number The order number.
	 * @param array<string, mixed> $data   Its details.
	 */
	public static function send( string $action, int $id, string $number, array $data ): void {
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
