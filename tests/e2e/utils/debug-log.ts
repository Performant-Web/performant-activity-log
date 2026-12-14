import { execFileSync } from 'node:child_process';

// wp-content/debug.log of the site under test, read and cleared through wp-env's tests-cli
// container, or directly when the tests run inside the site's own container (bin/check sets
// PERFLOG_WP_ROOT to the WordPress folder).
const PLUGIN_PATH = 'plugins/performant-activity-log/';

function testsCli( script: string ): string {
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

/** Test-only events table for the log screen (tests/e2e/fixtures/log-events.php): 55 known events, or no table. */
export function logEvents( action: 'seed' | 'drop' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/log-events.php ${ action }` );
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
