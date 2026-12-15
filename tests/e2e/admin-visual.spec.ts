import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { logEvents, testsCli } from './utils/debug-log';

// Visual regression (#100, QUALITY §2, STANDARDS §7.5): the Log tab (filters, the first 10 rows, one
// open Details row with a diff) and the Settings tab, left-to-right and right-to-left. Baselines are
// made in the dev image (chrome-linux). To accept a change on purpose, run the spec there with
// --update-snapshots and show the before and after in the PR.
//
// Right-to-left without a language pack: tests/e2e/fixtures/rtl.php, copied into mu-plugins, turns
// the locale rtl while the option perflog_e2e_rtl is 1. The site timezone is UTC for the spec, so the
// seeded times render the same everywhere.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const LOG = 'tools.php?page=perflog';
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const MU_PLUGIN = 'wp-content/mu-plugins/perflog-e2e-rtl.php';
const SHOT = { maxDiffPixelRatio: 0.01, threshold: 0.05, animations: 'disabled' } as const;

function option( name: string ): string {
	return testsCli( `wp option get ${ name } 2>/dev/null || true` ).trim();
}

function rtl( on: boolean ): void {
	testsCli(
		on
			? `wp option update perflog_e2e_rtl 1 --autoload=no >/dev/null`
			: `wp option delete perflog_e2e_rtl >/dev/null 2>&1 || true`
	);
}

/** Only our screen's own content: other plugins' notices are not ours to shoot. */
async function steady( page: Page ): Promise< void > {
	await page.addStyleTag( { content: '.wrap.perflog .notice:not(.perflog-notice) { display: none !important; }' } );
	// The admin bar's empty middle: a corner would open its account menu in one direction or the other.
	await page.mouse.move( ( page.viewportSize()?.width ?? 1280 ) / 2, 4 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	await page.evaluate( () => document.fonts.ready );
}

/** The Log tab with the first 10 rows and the newest row's Details (a page edit's diff) open. */
async function shootLog( page: Page, name: string ): Promise< void > {
	const events = page.locator( 'tr.perflog-event' );
	await expect( events ).toHaveCount( 50 );
	await expect( events.nth( 0 ) ).toContainText( 'Edited page “New page title”' );
	await page.evaluate( () => {
		document.querySelectorAll( 'tr.perflog-event' ).forEach( ( row, index ) => {
			if ( index >= 10 ) {
				row.nextElementSibling?.remove();
				row.remove();
			}
		} );
	} );
	const details = events.nth( 0 ).getByRole( 'button', { name: /^Details/ } );
	await details.click();
	await expect( details ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( page.locator( '.perflog-details table.diff' ).first() ).toBeVisible();
	await steady( page );
	await expect( page.locator( '.wrap.perflog' ) ).toHaveScreenshot( name, {
		...SHOT,
		mask: [ page.locator( '.perflog-prune-status' ) ],
	} );
}

async function shootSettings( page: Page, name: string ): Promise< void > {
	await expect( page.getByLabel( 'Keep events for', { exact: true } ) ).toHaveValue( '60' );
	await steady( page );
	await expect( page.locator( '.wrap.perflog' ) ).toHaveScreenshot( name, SHOT );
}

test.describe( 'Admin screens, visual', () => {
	let timezone = '';
	let offset = '';

	test.beforeAll( () => {
		timezone = option( 'timezone_string' );
		offset = option( 'gmt_offset' );
		testsCli( 'wp option update timezone_string UTC >/dev/null' );
		testsCli(
			`mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-activity-log/tests/e2e/fixtures/rtl.php ${ MU_PLUGIN }`
		);
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		testsCli( 'wp option delete perflog_settings >/dev/null 2>&1 || true' );
		logEvents( 'seed' );
		logEvents( 'diff' );
	} );

	test.afterEach( () => {
		rtl( false );
	} );

	test.afterAll( () => {
		rtl( false );
		testsCli( `rm -f ${ MU_PLUGIN }` );
		testsCli( `wp option update timezone_string '${ timezone.replace( /'/g, '' ) }' >/dev/null` );

		// Nothing of the spec stays behind.
		expect( option( 'perflog_e2e_rtl' ) ).toBe( '' );
		expect( testsCli( `test -e ${ MU_PLUGIN } && echo yes || echo no` ).trim() ).toBe( 'no' );
		expect( option( 'timezone_string' ) ).toBe( timezone );
		expect( option( 'gmt_offset' ) ).toBe( offset );
	} );

	test( 'the Log tab, left-to-right', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
		await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
		await shootLog( page, 'log-ltr.png' );
	} );

	test( 'the Log tab, right-to-left', async ( { admin, page } ) => {
		rtl( true );
		await admin.visitAdminPage( LOG );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
		await shootLog( page, 'log-rtl.png' );
	} );

	test( 'the Settings tab, left-to-right', async ( { admin, page } ) => {
		await admin.visitAdminPage( SETTINGS );
		await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
		await shootSettings( page, 'settings-ltr.png' );
	} );

	test( 'the Settings tab, right-to-left', async ( { admin, page } ) => {
		rtl( true );
		await admin.visitAdminPage( SETTINGS );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
		await shootSettings( page, 'settings-rtl.png' );
	} );
} );
