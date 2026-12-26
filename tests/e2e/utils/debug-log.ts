import { execFileSync } from 'node:child_process';

// wp-content/debug.log of the site under test, read and cleared through wp-env's tests-cli
// container, or directly when the tests run inside the site's own container (bin/check sets
// PERFLOG_WP_ROOT to the WordPress folder).
const PLUGIN_PATH = 'plugins/performant-activity-log/';

export function testsCli( script: string ): string {
	const options = { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } as const;
	const root = process.env.PERFLOG_WP_ROOT;
	if ( root ) {
		return execFileSync( 'sh', [ '-c', script ], { ...options, cwd: root } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], options );
}

export function clearDebugLog(): void {
	testsCli( ': > wp-content/debug.log' );
}

/** Test-only switch: a deliberate PHP notice from our plugin's folder (tests/e2e/fixtures/deliberate-notice.php). */
export function deliberateNotice( on: boolean ): void {
	testsCli(
		on
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/deliberate-notice-loader.php wp-content/mu-plugins/perflog-deliberate-notice.php'
			: 'rm -f wp-content/mu-plugins/perflog-deliberate-notice.php'
	);
}

export function readDebugLog(): string {
	return testsCli( 'cat wp-content/debug.log 2>/dev/null || true' );
}

/**
 * Lines that are ours: anything mentioning our plugin's files, and any fatal error.
 * Core and other plugins may log deprecations on trunk or new PHP versions; those aren't ours to fix.
 */
export function ourLogLines( log: string ): string[] {
	return log
		.split( '\n' )
		.filter( ( line ) => line.includes( PLUGIN_PATH ) || /PHP Fatal error/.test( line ) );
}

/** Test-only events for the Events screen (tests/e2e/fixtures/events.php). */
export function e2eEvents( action: 'add' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/events.php ${ action }` );
}

/** Test-only run-log rows for the Log screen (tests/e2e/fixtures/log.php). */
export function e2eLog( action: 'add' | 'empty' | 'drop' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/log.php ${ action }` );
}

/** Test-only events table for the log screen (tests/e2e/fixtures/log-events.php): 55 known events, no table, its rows, a failed write, whether one is stored, or one more event with a diff. */
export function logEvents( action: 'seed' | 'drop' | 'dump' | 'fail' | 'error' | 'diff' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/log-events.php ${ action }` );
}

/** Test-only editor account (no manage_options). The password is letters and digits only. */
export function editorAccount( action: 'create' | 'delete', login: string, password = '' ): void {
	testsCli(
		action === 'create'
			? `wp user create ${ login } ${ login }@example.com --role=editor --user_pass=${ password }`
			: `wp user delete ${ login } --yes`
	);
}

/** Test-only: reset the events table and the login_tester account, or read the auth events (tests/e2e/fixtures/login-events.php). */
export function loginEvents( action: 'reset' | 'read' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/login-events.php ${ action }` );
}

/** Test-only: empty the events table, or read one post's content events (tests/e2e/fixtures/content-events.php). */
export function contentEvents( action: 'reset' | 'read', postId = 0 ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/content-events.php ${ action } ${ action === 'read' ? String( postId ) : '' }` );
}

/** Test-only: deactivate a plugin silently and empty the events table, or read its plugin events (tests/e2e/fixtures/plugin-events.php). */
export function pluginEvents( action: 'reset' | 'read', file: string ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/plugin-events.php ${ action } ${ file }` );
}

/** Test-only: a pending comment and an image, the media and comment events, or cleanup (tests/e2e/fixtures/media-comment-events.php). */
export function mediaCommentEvents( action: 'setup' | 'read' | 'cleanup' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/media-comment-events.php ${ action }` );
}

/** Test-only: set the site title and empty the events table (prints the title before), or read the blogname setting events (tests/e2e/fixtures/settings-events.php). */
export function settingsEvents( action: 'reset' | 'read', title = '' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/settings-events.php ${ action } ${ action === 'reset' ? `'${ title.replace( /'/g, '' ) }'` : '' }` );
}

/** Test-only: a priced product and an empty events table, the product's woocommerce events, or cleanup (tests/e2e/fixtures/woocommerce-product-events.php). */
export function wooProductEvents( action: 'setup' | 'read' | 'cleanup', productId = 0 ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/woocommerce-product-events.php ${ action } ${ action === 'setup' ? '' : String( productId ) }` );
}

/** Test-only: a Processing order and an empty events table (prints its ID and admin edit URL), the order's woocommerce events, or cleanup (tests/e2e/fixtures/woocommerce-order-events.php). */
export function wooOrderEvents( action: 'setup' | 'read' | 'cleanup', orderId = 0 ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/woocommerce-order-events.php ${ action } ${ action === 'setup' ? '' : String( orderId ) }` );
}

/** Test-only: the store's currency set and an empty events table, or the currency's woocommerce events, or the currency put back (tests/e2e/fixtures/woocommerce-settings-events.php). */
export function wooSettingsEvents( action: 'setup' | 'read' | 'cleanup', currency = '' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/woocommerce-settings-events.php ${ action } ${ currency.replace( /[^A-Z]/g, '' ) }` );
}

/** `wp performant-log list` with these options (letters, digits, `-`, `=` and `_` only), and what it prints. */
export function performantLogList( options: string[] ): string {
	const safe = options.map( ( option ) => option.replace( /[^A-Za-z0-9=_-]/g, '' ) );
	return testsCli( `wp performant-log list ${ safe.join( ' ' ) }` );
}

/**
 * Test-only performance harness (tests/e2e/fixtures/perf-mu-plugin.php, QUALITY §5): `on` copies it into
 * the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function perfHarness( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/perf-mu-plugin.php wp-content/mu-plugins/perflog-perf.php && rm -f wp-content/perflog-perf.json'
			: 'rm -f wp-content/mu-plugins/perflog-perf.php wp-content/perflog-perf.json'
	);
}

/** The harness's samples so far, keyed by request URI, then emptied. */
export function perfSamples(): Record< string, { queries: number; query_ms: number; memory: number; total_ms: number }[] > {
	const json = testsCli( 'cat wp-content/perflog-perf.json 2>/dev/null || true; rm -f wp-content/perflog-perf.json' );
	return json.trim() ? JSON.parse( json ) : {};
}

/** The harness's samples so far, keyed by request URI, left in place; {} while the file is being written. */
export function perfPeek(): Record< string, { queries: number; query_ms: number; memory: number; total_ms: number }[] > {
	try {
		const json = testsCli( 'cat wp-content/perflog-perf.json 2>/dev/null || true' );
		return json.trim() ? JSON.parse( json ) : {};
	} catch {
		return {};
	}
}

/**
 * Test-only write-once fixture (tests/e2e/fixtures/write-once.php, #82): `on` copies it into the tests
 * site's mu-plugins, `off` removes it and any of its cron events.
 */
export function writeOnceFixture( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/write-once.php wp-content/mu-plugins/perflog-write-once.php'
			: 'rm -f wp-content/mu-plugins/perflog-write-once.php; wp cron event delete perflog_write_once_cron >/dev/null 2>&1 || true'
	);
}

/**
 * Get one wp-cron.php request ready for `/wp-cron.php?doing_wp_cron=<lock>`: run any other event that
 * is due (so it is the only one), schedule perflog_write_once_cron as due, and set the cron lock.
 */
export function armWriteOnceCron( lock: string ): void {
	const safe = lock.replace( /[^0-9.]/g, '' );
	testsCli(
		`wp cron event run --due-now >/dev/null 2>&1; wp eval 'wp_schedule_single_event( time() - 60, "perflog_write_once_cron" ); set_transient( "doing_cron", "${ safe }" );'`
	);
}

/**
 * Test-only outbound request logger (tests/e2e/fixtures/outbound-logger.php, QUALITY §3): `on` copies it
 * into the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function outboundLogger( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/outbound-logger.php wp-content/mu-plugins/perflog-outbound.php && rm -f wp-content/perflog-outbound.jsonl'
			: 'rm -f wp-content/mu-plugins/perflog-outbound.php wp-content/perflog-outbound.jsonl'
	);
}

export type OutboundRequest = { url: string; loopback: boolean; callers: string[] };

/** The requests the logger has seen so far, then emptied. */
export function outboundRequests(): OutboundRequest[] {
	const lines = testsCli( 'cat wp-content/perflog-outbound.jsonl 2>/dev/null || true; rm -f wp-content/perflog-outbound.jsonl' );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as OutboundRequest );
}

/**
 * Test-only mail logger (tests/e2e/fixtures/mail-logger.php, QUALITY §3, #121): `on` copies it into
 * the tests site's mu-plugins with an empty log, `off` removes it and its log.
 */
export function mailLogger( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/mail-logger.php wp-content/mu-plugins/perflog-mail.php && rm -f wp-content/perflog-mail.jsonl'
			: 'rm -f wp-content/mu-plugins/perflog-mail.php wp-content/perflog-mail.jsonl'
	);
}

export type MailCall = { subject: string; recipients: number; callers: string[] };

/** The wp_mail() calls the logger has seen so far, then emptied. */
export function mailCalls(): MailCall[] {
	const lines = testsCli( 'cat wp-content/perflog-mail.jsonl 2>/dev/null || true; rm -f wp-content/perflog-mail.jsonl' );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as MailCall );
}

/** Run every cron event that is due, as WP-Cron would. */
export function runDueCron(): void {
	testsCli( 'wp cron event run --due-now' );
}

/** Each autoloaded option's size in bytes (name and value), keyed by name. */
export function autoloadedOptions(): Record< string, number > {
	return JSON.parse(
		testsCli( `wp eval '$sizes = array(); foreach ( wp_load_alloptions() as $name => $value ) { $sizes[ $name ] = strlen( $name ) + strlen( (string) $value ); } echo wp_json_encode( $sizes );'` )
	);
}

/** Delete our options (perflog_*), so the next activation starts as a first one. */
export function forgetOurOptions(): void {
	testsCli( `wp option list --search='perflog_*' --field=option_name | xargs -r -n1 wp option delete` );
}

/**
 * The site language: `de_DE` with a test-only German translation of our domain
 * (tests/e2e/fixtures/performant-activity-log-de_DE.l10n.php), or back to English with the file removed.
 */
export function siteLanguage( locale: 'de_DE' | 'en_US' ): void {
	// WordPress accepts a site language only if core has a translation file for it: the same file stands in.
	const fixture = 'wp-content/plugins/performant-activity-log/tests/e2e/fixtures/performant-activity-log-de_DE.l10n.php';
	testsCli(
		locale === 'de_DE'
			? `mkdir -p wp-content/languages/plugins && cp ${ fixture } wp-content/languages/plugins/ && cp ${ fixture } wp-content/languages/de_DE.l10n.php && wp option update WPLANG de_DE`
			: "wp option update WPLANG '' && rm -f wp-content/languages/plugins/performant-activity-log-de_DE.l10n.php wp-content/languages/de_DE.l10n.php"
	);
}

/** Test-only: HPOS turned on (prints the setting before), the compatible plugins for HPOS (or, with `cart_checkout_blocks`, the cart and checkout blocks), or the setting put back (tests/e2e/fixtures/woocommerce-hpos.php). */
export function wooHpos( action: 'setup' | 'compatible' | 'cleanup', arg: 'yes' | 'no' | 'cart_checkout_blocks' | '' = '' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/woocommerce-hpos.php ${ action } ${ arg }` );
}

/**
 * WP-CLI on the site under test, for a command the spec builds from its own constants (never from
 * test input). A failing command returns what it printed to stdout, so the spec can decide.
 */
export function wpCli( command: string ): string {
	return testsCli( `wp ${ command } || true` );
}

/** Delete the settings option, so the Settings tab reads the defaults again. */
export function resetSettings(): void {
	testsCli( 'wp option delete perflog_settings || true' );
}

/** Test-only account with this role (subscriber, editor, …). The password is letters and digits only. */
export function roleAccount( action: 'create' | 'delete', login: string, role = 'subscriber', password = '' ): void {
	testsCli(
		action === 'create'
			? `wp user create ${ login } ${ login }@example.com --role=${ role.replace( /[^a-z_]/g, '' ) } --user_pass=${ password }`
			: `wp user delete ${ login } --yes`
	);
}

/**
 * Test-only security probe (tests/e2e/fixtures/security-probe.php, #42): `on` copies it into the tests
 * site's mu-plugins, `off` removes it.
 */
export function securityProbe( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/security-probe.php wp-content/mu-plugins/perflog-security-probe.php'
			: 'rm -f wp-content/mu-plugins/perflog-security-probe.php'
	);
}

/** Whether the events table exists: `yes` or `no`. */
export function eventsTable(): string {
	return testsCli( `wp eval 'echo \\Performant\\ActivityLog\\Store::exists() ? "yes" : "no";'` ).trim();
}

/** The stored settings option as JSON (`null` when there is none), network-wide on multisite. */
export function storedSettings(): string {
	return testsCli(
		`wp eval 'echo wp_json_encode( is_multisite() ? get_site_option( "perflog_settings", null ) : get_option( "perflog_settings", null ) );'`
	).trim();
}

/** Test-only: run the daily prune now with WP-CLI's cron runner, or forget its status (#32). */
export function prune( action: 'run' | 'forget' ): void {
	testsCli( action === 'run' ? 'wp cron event run perflog_prune' : 'wp option delete perflog_prune_status' );
}

/** Test-only: a category to rename and an empty events table (prints the category's ID), or remove it (tests/e2e/fixtures/taxonomy-events.php). */
export function taxonomyEvents( action: 'setup' | 'cleanup' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/taxonomy-events.php ${ action }` );
}
