<?php
/**
 * The few WooCommerce classes and methods Listeners\WooProducts uses, for PHPStan only (scanFiles:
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
