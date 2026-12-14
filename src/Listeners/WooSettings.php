<?php
/**
 * Which WooCommerce settings tab is being saved, if any.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Tracks WooCommerce's settings save (F1): from `woocommerce_settings_save_<tab>`, early, until
 * `woocommerce_update_options`, late. Listeners\Settings asks tab() and records each option change in
 * that window once, as a `woocommerce` event, so masking stays in one place. Hooked only when
 * WooCommerce is active; costs no query.
 */
final class WooSettings {

	/**
	 * The tab being saved, or null outside a save.
	 *
	 * @var string|null
	 */
	private static ?string $tab = null;

	/**
	 * Hook up. WooCommerce knows the tab only once its settings form's nonce has passed, so the
	 * save hook for that tab is added then.
	 */
	public function hook(): void {
		add_action( 'check_admin_referer', array( $this, 'verified' ), 10, 2 );
		add_action( 'woocommerce_update_options', array( $this, 'ended' ), 999 );
	}

	/**
	 * The tab being saved, or null outside a save.
	 *
	 * @return string|null
	 */
	public static function tab(): ?string {
		return self::$tab;
	}

	/**
	 * A nonce was checked: when it is WooCommerce's settings form, follow the save of its tab.
	 *
	 * @param mixed $action The nonce action.
	 * @param mixed $result False when the nonce failed, 1 or 2 when it passed.
	 */
	public function verified( $action, $result ): void {
		global $current_tab;
		if ( 'woocommerce-settings' !== $action || ! $result || ! is_string( $current_tab ) || '' === $current_tab ) {
			return;
		}
		add_action( 'woocommerce_settings_save_' . $current_tab, array( $this, 'started' ), 1 );
	}

	/**
	 * A tab's save started; its hook name holds the tab.
	 */
	public function started(): void {
		self::$tab = substr( (string) current_action(), strlen( 'woocommerce_settings_save_' ) );
	}

	/**
	 * The save ended.
	 */
	public function ended(): void {
		self::$tab = null;
	}
}
