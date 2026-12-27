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
		add_action( 'admin_init', array( StoreSchema::class, 'maybe_upgrade' ) );
		// Admin requests only, as above: put the daily prune back if it went missing (F3).
		add_action( 'admin_init', array( Pruner::class, 'schedule' ) );
		// Every request: WP-Cron fires the prune on whichever request runs it.
		Pruner::hook();
		// Every request, as above: the weekly summary (F8) is sent on whichever request runs WP-Cron.
		WeeklySummary::hook();
		// Core's suggested privacy-policy text (CORE C13): built from constants, no query.
		add_action( 'admin_init', array( self::class, 'add_privacy_policy_content' ) );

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
		// Every request: terms are edited in the admin, over REST, by importers and by WP-CLI.
		( new Listeners\Taxonomies() )->hook();
		// Every request: menus are saved in the admin, in the Customizer, over REST and by WP-CLI.
		( new Listeners\Menus() )->hook();
		// Every request: widgets are saved in the admin, in the Customizer, over REST and by WP-CLI.
		( new Listeners\Widgets() )->hook();
		// Every request: automatic updates run under cron, and WP-CLI installs and updates too.
		( new Listeners\Extensions() )->hook();
		// Every request: language packs install with the same upgraders, in cron, the admin and WP-CLI.
		( new Listeners\Translations() )->hook();
		// Every request: the Site Editor saves over REST, with no query on a page load.
		( new Listeners\SiteEditor() )->hook();
		// Every request: settings change in the admin, over REST, in WP-CLI and during plugin activation.
		( new Listeners\Settings() )->hook();
		// Every request: requests are made in the admin and confirmed through the emailed link on wp-login.php.
		( new Listeners\PrivacyRequests() )->hook();
		// Every request: a send can fail anywhere (a form, cron, WP-CLI); hooking costs no query.
		( new Listeners\Mail() )->hook();
		// Every request: the weekly Site Health check runs in WP-Cron; hooking costs no query.
		( new Listeners\HealthStatus() )->hook();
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
			$orders = new Listeners\WooOrders();
			$orders->hook();
			// Stock changes, with the order (if any) the orders listener says is behind them.
			( new Listeners\WooStock( $orders ) )->hook();
		}

		// Every request: the export and the erasure run over admin-ajax and WP-CLI; the filter costs nothing until then.
		( new PrivacyExporter() )->hook();
		( new PrivacyEraser() )->hook();

		// Every request that routes REST: only the hook is added; the routes cost no query (F18).
		Rest\EventsController::hook();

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
	 * Offer the log's paragraph for Settings → Privacy's policy guide. Hooked on admin_init, as
	 * wp_add_privacy_policy_content() asks.
	 */
	public static function add_privacy_policy_content(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Performant Activity Log', 'performant-activity-log' ), wp_kses_post( wpautop( self::privacy_policy_text(), false ) ) );
		}
	}

	/**
	 * What the log stores about people and for how long (SPEC §10), without reading the settings.
	 */
	public static function privacy_policy_text(): string {
		return implode(
			"\n\n",
			array(
				__( 'This site keeps an activity log of changes made to it, such as logins, failed logins, content edits and settings changes, so administrators can see who changed what, and when.', 'performant-activity-log' ),
				__( 'Each entry stores the user who made the change (their user ID and display name), what changed, the time, the IP address it came from, and a short summary of the browser and operating system (such as "Firefox on Windows"), never the full browser string. The IP address is stored in full, anonymised to its network (the last part removed), or not at all, as chosen in Tools → Activity Log → Settings.', 'performant-activity-log' ),
				sprintf(
					/* translators: %s: the default number of days. */
					__( 'Entries are kept for the number of days set in Tools → Activity Log → Settings (%s unless changed), and only the most recent entries up to the maximum set there; a daily clean-up removes the rest. By default, only administrators can see the log. It is never sent anywhere.', 'performant-activity-log' ),
					sprintf(
						/* translators: %s: a number of days. */
						_n( '%s day', '%s days', Settings::DEFAULTS['retention_days'], 'performant-activity-log' ),
						number_format_i18n( Settings::DEFAULTS['retention_days'] )
					)
				),
			)
		);
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3): no listener reads or writes orders in the posts table, the orders listener uses
	 * WooCommerce's order hooks only (the Store API fires them too), and nothing is added to the checkout.
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFLOG_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFLOG_FILE, true );
		}
	}
}
