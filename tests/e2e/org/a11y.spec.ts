import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { logEvents, resetSettings } from '../utils/debug-log';

// Org pain suite, accessibility (QUALITY §3, SPEC §6 F2, CORE C3, #43): axe-core on each of our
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
const PLUGIN = 'performant-activity-log/performant-activity-log';
const SCREEN = 'tools.php?page=perflog';
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( tags ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: [ [ '#wpbody-content' ] ] }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, TAGS );
}

async function expectAccessible( page: Page, name: string ): Promise< void > {
	const violations = await axeViolations( page );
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
} );
