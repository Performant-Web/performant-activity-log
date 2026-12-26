<?php
/**
 * The few WooCommerce classes and methods Listeners\WooProducts and WooOrders use, for PHPStan only (scanFiles:
 * never loaded). Signatures as in WooCommerce 10.
 *
 * @package Performant\ActivityLog
 */

// phpcs:disable

class WooCommerce {}

class WC_Data {
	/** @return int */
	public function get_id() {}
	/** @return array<string, mixed> */
	public function get_data() {}
	/** @return array<string, mixed> */
	public function get_changes() {}
}

class WC_Product extends WC_Data {
	/** @return string */
	public function get_type() {}
	/** @return int */
	public function get_parent_id( string $context = 'view' ) {}
	/** @return string */
	public function get_name( string $context = 'view' ) {}
	/** @return bool */
	public function managing_stock() {}
	/** @return int|float|null */
	public function get_stock_quantity( string $context = 'view' ) {}
	/**
	 * @param string|string[] $type
	 * @return bool
	 */
	public function is_type( $type ) {}
}

class WC_Product_Factory {
	/** @return string|false */
	public static function get_product_type( int $product_id ) {}
}

abstract class WC_Abstract_Order extends WC_Data {
	/** @return string */
	public function get_type() {}
	/** @return string */
	public function get_currency( string $context = 'view' ) {}
	/** @return string */
	public function get_status( string $context = 'view' ) {}
}

class WC_Order extends WC_Abstract_Order {
	/** @return array<int, WC_Order_Item> */
	public function get_items( $types = 'line_item' ) {}
	/** @return string */
	public function get_order_number() {}
}

class WC_Order_Refund extends WC_Abstract_Order {
	/** @return int */
	public function get_parent_id( string $context = 'view' ) {}
	/** @return string */
	public function get_amount( string $context = 'view' ) {}
}

class WC_Order_Item_Product extends WC_Order_Item {
	/** @return int */
	public function get_product_id( string $context = 'view' ) {}
	/** @return int */
	public function get_variation_id( string $context = 'view' ) {}
}

class WC_Order_Item extends WC_Data {
	/** @return int */
	public function get_order_id( string $context = 'view' ) {}
}

/** @return WC_Order|WC_Order_Refund|false */
function wc_get_order( $the_order = false ) {}

/** @return int|float */
function wc_stock_amount( $amount ) {}

/** @return string */
function wc_get_order_status_name( string $status ) {}

/** @return int */
function wc_get_order_id_by_order_item_id( int $item_id ) {}
