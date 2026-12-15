<?php
/**
 * Plugin entry point.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Admin requests only: a front-end request never checks the schema version (SPEC §8).
		add_action( 'admin_init', array( Store::class, 'maybe_upgrade' ) );
		// Admin requests only, as above: put the daily prune back if it went missing (F3).
		add_action( 'admin_init', array( Pruner::class, 'schedule' ) );
		// Every request: WP-Cron fires the prune on whichever request runs it.
		Pruner::hook();

		if ( is_admin() ) {
			( new Admin\LogScreen() )->hook();
			( new Admin\SettingsScreen() )->hook();
			// Its script loads on the Support tab only; the block is built only when the tab is open.
			( new Admin\SupportScreen() )->hook();
			// Registers on the Dashboard only when switched on (F2): off, it adds no query (SPEC §8).
			( new Admin\DashboardWidget() )->hook();
			// Users → Profile only: show_user_profile fires on no other screen (SPEC §8).
			( new Admin\ProfileActivity() )->hook();
			// Site Health → Info only: core applies the filter there and nowhere else.
			( new SiteHealth() )->hook();
		}

		// Every request: logins and user changes happen on the front end, in the admin and over REST.
		( new Listeners\Auth() )->hook();
		( new Listeners\Users() )->hook();
		// Every request: posts are saved from the editor, over REST, by cron and by WP-CLI.
		( new Listeners\Content() )->hook();
		// Every request: media is edited over REST and admin-ajax, and comments are moderated by cron.
		( new Listeners\Media() )->hook();
		( new Listeners\Comments() )->hook();
		// Every request: automatic updates run under cron, and WP-CLI installs and updates too.
		( new Listeners\Extensions() )->hook();
		// Every request: settings change in the admin, over REST, in WP-CLI and during plugin activation.
		( new Listeners\Settings() )->hook();
		// Multisite only: sites and network users change in the Network Admin, over WP-CLI and in a site's admin.
		if ( is_multisite() ) {
			( new Listeners\Network() )->hook();
		}
		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );
		// Only with WooCommerce, which has loaded by now (boot() runs on plugins_loaded).
		if ( class_exists( 'WooCommerce' ) ) {
			( new Listeners\WooProducts() )->hook();
			( new Listeners\WooSettings() )->hook();
			// Orders change at checkout, in the admin, over REST, by payment webhooks and by cron.
			( new Listeners\WooOrders() )->hook();
		}

		// Every request: the export and the erasure run over admin-ajax and WP-CLI; the filter costs nothing until then.
		( new PrivacyExporter() )->hook();
		( new PrivacyEraser() )->hook();

		// WP-CLI only: a web request never loads the command's class.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli\ListCommand::register();
		}

		// Early, so a filter at the default priority can let an ignored event through.
		add_filter( 'perflog_ignore', array( Recorder::class, 'ignore_by_default' ), 5, 2 );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perflog_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS, STANDARDS §7.3): no listener reads
	 * or writes orders in the posts table; the orders listener uses WooCommerce's order hooks only.
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFLOG_FILE, true );
		}
	}
}
