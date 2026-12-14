import path from 'node:path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { contentEvents } from './utils/debug-log';

// The diff view (#29, SPEC §9 "edit a page → the event with a diff"): edit a page in the block
// editor, then open the event's Details on Tools → Activity Log with the keyboard.
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Log screen diff', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPages();
	} );

	test( 'an edited page’s Details opened with the keyboard show the old and new title', async ( { admin, editor, page, requestUtils } ) => {
		const created = await requestUtils.createPage( {
			title: 'Old page title',
			content: '<!-- wp:paragraph -->\n<p>Old page text</p>\n<!-- /wp:paragraph -->',
			status: 'publish',
		} );
		contentEvents( 'reset' );

		await admin.editPost( created.id );
		await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).click();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'New page title' );
		await editor.canvas.getByRole( 'document', { name: 'Block: Paragraph' } ).click();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'New page text' );
		await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
		await expect( page.locator( '.components-snackbar', { hasText: 'Page updated.' } ) ).toBeVisible();

		await admin.visitAdminPage( 'tools.php?page=perflog' );
		const event = page.locator( 'tr.perflog-event', { hasText: 'Edited page “New page title”' } );
		const details = event.getByRole( 'button', { name: /^Details/ } );
		// The user link comes just before the button: Tab moves on to it, Enter opens it.
		await event.locator( '.column-who a' ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( details ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( details ).toHaveAttribute( 'aria-expanded', 'true' );

		const region = page.locator( `#${ await details.getAttribute( 'aria-controls' ) }` );
		const title = region.locator( 'table.diff', { has: page.locator( 'caption', { hasText: /^Title$/ } ) } );
		await expect( title ).toBeVisible();
		await expect( title.locator( '.diff-deletedline' ) ).toContainText( 'Old page title' );
		await expect( title.locator( '.diff-addedline' ) ).toContainText( 'New page title' );
		await expect( region.locator( 'table.diff caption', { hasText: /^Content$/ } ) ).toBeVisible();
		await expect( region.locator( 'ins', { hasText: 'New' } ).first() ).toBeVisible();

		await region.screenshot( { path: path.join( process.env.WP_ARTIFACTS_PATH ?? 'artifacts', 'log-diff.png' ) } );
	} );
} );
