import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { logEvents, resetSettings, wpCli } from '../utils/debug-log';

// Org pain suite, accessibility (QUALITY §3, SPEC §6 F2, CORE C3, #43, #147): axe-core on each of our
// screens, failing on any violation of impact serious or critical. Moderate and minor ones are
// attached to the test's report, not failed on.
//
// axe-core is injected from node_modules (the dev image's copy, which CI's dev-check uses too),
// not through @axe-core/playwright: the image doesn't have that wrapper, and calling axe.run()
// ourselves is all the wrapper would do here.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix. Nothing inside #wpbody-content is
// excluded today; a core violation there would be excluded here by selector, with its core ticket.
// The Profile and Dashboard checks narrow the include to our own block, so core's markup around it
// (the profile form, the other Dashboard widgets) is not what they check.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const SCREEN = 'tools.php?page=perflog';
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const WRAPPER = [ '#wpbody-content' ];
// The events table's name is Store::table(), so the empty-log state is made by truncating it through PHP.
const EMPTY_LOG = `eval 'global $wpdb; $wpdb->query( "TRUNCATE TABLE " . Performant\\ActivityLog\\Store::table() );'`;
const MISSING = 'The log table is missing. Repair creates it again; your settings are kept.';
const LOST = /events? could not be saved/;

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page, include: string[] ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( { tags, selectors } ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: selectors.map( ( s: string ) => [ s ] ) }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, { tags: TAGS, selectors: include } );
}

async function expectAccessible( page: Page, name: string, include: string[] = WRAPPER ): Promise< void > {
	const violations = await axeViolations( page, include );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

test.describe( 'Org pain suite: accessibility', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		logEvents( 'seed' );
		resetSettings();
	} );

	test.afterEach( () => {
		resetSettings();
	} );

	test( 'the log screen, with filters set and a Details row open', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Search the log', { exact: true } ).fill( 'Post' );
		await page.getByLabel( 'Type', { exact: true } ).selectOption( 'content' );
		await page.getByLabel( 'From', { exact: true } ).fill( '2026-10-01' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( page.getByRole( 'link', { name: 'Clear filters' } ) ).toBeVisible();

		const first = page.locator( 'tr.perflog-event' ).nth( 0 );
		await first.getByRole( 'button', { name: /^Details/ } ).click();
		await expect( page.locator( 'tr.perflog-details:visible' ) ).toHaveCount( 1 );

		await expectAccessible( page, 'log-screen' );
	} );

	test( 'the Settings tab', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ SCREEN }&tab=settings` );
		await expect( page.getByRole( 'button', { name: 'Save Changes' } ) ).toBeVisible();
		await expectAccessible( page, 'settings' );
	} );

	test( 'the Support tab', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ SCREEN }&tab=support` );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Support' );
		await expectAccessible( page, 'support' );
	} );

	test( 'My activity on the profile, with one row', async ( { admin, page } ) => {
		// The seed's 55 events are the admin's too, and the section shows the 20 newest: empty the table first, so one row is the whole list.
		wpCli( EMPTY_LOG );
		wpCli( `eval 'perflog_record( array( "user_id" => 1, "type" => "test", "action" => "a11y", "summary" => "Accessibility check event" ) );'` );
		await admin.visitAdminPage( 'profile.php' );
		await expect( page.getByRole( 'heading', { name: 'My activity' } ) ).toBeVisible();
		await expect( page.locator( 'table.perflog-profile tbody tr' ) ).toHaveCount( 1 );

		await expectAccessible( page, 'profile-my-activity', [ '#perflog-my-activity', 'table.perflog-profile' ] );
	} );

	test( 'the Dashboard widget, switched on, with five rows', async ( { admin, page } ) => {
		wpCli( `option update perflog_settings '{"dashboard_widget":1}' --format=json` );
		logEvents( 'seed' );
		await admin.visitAdminPage( 'index.php' );
		const widget = page.locator( '#perflog_recent_activity' );
		await expect( widget.getByRole( 'heading', { name: 'Recent activity' } ) ).toBeVisible();
		await expect( widget.locator( 'li' ) ).toHaveCount( 5 );

		await expectAccessible( page, 'dashboard-widget', [ '#perflog_recent_activity' ] );
	} );

	test( 'the log screen, empty log', async ( { admin, page } ) => {
		wpCli( EMPTY_LOG );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByText( 'Nothing logged yet. Events appear here as people change things on your site.' ) ).toBeVisible();

		await expectAccessible( page, 'log-screen-empty' );
	} );

	test( 'the log screen, missing table with Repair', async ( { admin, page } ) => {
		logEvents( 'drop' );
		try {
			await admin.visitAdminPage( SCREEN );
			await expect( page.getByText( MISSING ) ).toBeVisible();
			await expect( page.getByRole( 'button', { name: 'Repair' } ) ).toBeVisible();

			await expectAccessible( page, 'log-screen-missing-table' );
		} finally {
			logEvents( 'seed' );
		}
	} );

	test( 'the log screen, failed-write notice', async ( { admin, page } ) => {
		logEvents( 'fail' );
		await admin.visitAdminPage( SCREEN );
		const notice = page.locator( '.perflog-write-error' );
		await expect( notice ).toContainText( LOST );
		await expect( notice.getByRole( 'button', { name: 'Dismiss' } ) ).toBeVisible();

		await expectAccessible( page, 'log-screen-failed-write' );
	} );
} );
