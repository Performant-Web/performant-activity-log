import path from 'node:path';
import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// The wordpress.org screenshots (#52, WPORG.md "Before submitting"): the real screens, re-made with
// one command whenever they change. Skipped in normal runs (playwright.config.ts leaves out
// @screenshots unless it is asked for). Regenerate on the dev stack with
//
//   npx playwright test --grep @screenshots
//
// It writes .wordpress-org/screenshot-1.png … screenshot-4.png at 1280 × 800, which .distignore
// keeps out of the plugin zip. The events come from tests/e2e/fixtures/screenshot-events.php
// (neutral names, documentation IP ranges); the site timezone is UTC and the browser's clock is
// frozen, so two runs make the same pictures.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const LOG = 'tools.php?page=perflog';
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const FIXTURE = 'wp-content/plugins/performant-activity-log/tests/e2e/fixtures/screenshot-events.php';

test.use( { viewport: { width: 1280, height: 800 }, locale: 'en-US', colorScheme: 'light' } );

function option( name: string ): string {
	return testsCli( `wp option get ${ name } 2>/dev/null || true` ).trim();
}

function events( action: 'seed' | 'reset' ): void {
	testsCli( `wp eval-file ${ FIXTURE } ${ action }` );
}

/** Only our screen: no other plugin's notices, no update counts, no account name (it differs per stack). */
async function shoot( page: Page, n: number ): Promise< void > {
	await page.addStyleTag( {
		content: [
			'#wpbody-content .notice:not(.perflog-notice), #wpbody-content .update-nag { display: none !important; }',
			'#adminmenu .update-plugins, #adminmenu .awaiting-mod { visibility: hidden !important; }',
			// Query Monitor's timings change on every load; the footer names the WordPress version.
			'#wp-admin-bar-my-account, #wp-admin-bar-updates, #wp-admin-bar-query-monitor, #wpfooter { visibility: hidden !important; }',
		].join( '\n' ),
	} );
	await page.mouse.move( 640, 4 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	await page.evaluate( () => document.fonts.ready );
	await page.screenshot( {
		path: path.join( test.info().config.rootDir, '../../.wordpress-org', `screenshot-${ n }.png` ),
		animations: 'disabled',
		caret: 'hide',
	} );
}

/** Open the Details of the event whose summary is given. */
async function openDetails( page: Page, summary: string ): Promise< void > {
	const event = page.locator( 'tr.perflog-event', { hasText: summary } );
	const details = event.getByRole( 'button', { name: /^Details/ } );
	await details.click();
	await expect( details ).toHaveAttribute( 'aria-expanded', 'true' );
}

test.describe( 'wordpress.org screenshots', { tag: '@screenshots' }, () => {
	let timezone = '';
	let blogname = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		timezone = option( 'timezone_string' );
		blogname = option( 'blogname' );
		testsCli( 'wp option update timezone_string UTC >/dev/null' );
		testsCli( `wp option update blogname 'Example Store' >/dev/null` );
		testsCli( 'wp option delete perflog_settings >/dev/null 2>&1 || true' );
		events( 'seed' );
	} );

	test.afterAll( () => {
		testsCli( `wp option update timezone_string '${ timezone.replace( /'/g, '' ) }' >/dev/null` );
		testsCli( `wp option update blogname '${ blogname.replace( /'/g, `'\\''` ) }' >/dev/null` );
		// Last: the two option changes above are logged too.
		events( 'reset' );
	} );

	test.beforeEach( async ( { page } ) => {
		await page.clock.setFixedTime( new Date( '2026-12-14T12:00:00Z' ) );
	} );

	test( '1: the log, filtered to one user', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ LOG }&user_id=103` );
		await expect( page.locator( 'tr.perflog-event' ) ).toHaveCount( 7 );
		await expect( page.locator( 'tr.perflog-event', { hasText: 'Failed login for shop-manager (4 times)' } ) ).toBeVisible();
		await shoot( page, 1 );
	} );

	test( '2: a content edit’s before and after', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ LOG }&type=content` );
		await openDetails( page, 'Edited page “About Example Store”' );
		await expect( page.locator( '.perflog-details table.diff' ).first() ).toBeVisible();
		await shoot( page, 2 );
	} );

	test( '3: a settings change with its secret masked', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ LOG }&type=setting` );
		await openDetails( page, 'Changed setting example_store_payments' );
		await expect( page.locator( '.perflog-details table.diff' ).first() ).toContainText( '[masked]' );
		await shoot( page, 3 );
	} );

	test( '4: the Settings tab', async ( { admin, page } ) => {
		await admin.visitAdminPage( SETTINGS );
		await expect( page.getByLabel( 'Keep events for', { exact: true } ) ).toBeVisible();
		await shoot( page, 4 );
	} );
} );
