<?php
/**
 * WooCommerce's namespaced utilities Listeners\WooOrders calls, for PHPStan only (scanFiles: never
 * loaded). Apart from tests/phpstan-woocommerce-stubs.php, whose classes are global.
 *
 * @package Performant\ActivityLog
 */

// phpcs:disable

namespace Automattic\WooCommerce\Utilities;

class OrderUtil {
	/** @return bool */
	public static function custom_orders_table_usage_is_enabled() {}
}
