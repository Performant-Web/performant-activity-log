import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Tools → Activity Log → Statistics (F17): charts with tables, drawn on the server.
const LOG = 'tools.php?page=perflog';
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Statistics tab', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'opens by keyboard, switches to 7 days and shows a figure in the table', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
		await page.locator( '.nav-tab-active' ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'link', { name: 'Statistics', exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page ).toHaveURL( /tab=stats/ );

		await page.getByRole( 'link', { name: 'Last 7 days' } ).click();
		await expect( page ).toHaveURL( /days=7/ );
		await expect( page.getByRole( 'link', { name: 'Last 7 days' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { name: /^Last 7 days/ } ) ).toBeVisible();

		const table = page.getByRole( 'table', { name: 'Events by type' } );
		await expect( table ).toBeVisible();
		await expect( table.locator( 'tbody tr td' ).first() ).toHaveText( /^[\d,]+$/ );
		await expect( page.getByRole( 'img', { name: 'Events per day, by type' } ) ).toBeVisible();
		await page.screenshot( { path: test.info().outputPath( 'statistics-tab.png' ), fullPage: true } );
	} );
} );

test.describe( 'Statistics tab without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the same table shows', async ( { page } ) => {
		await page.goto( `/wp-admin/${ LOG }&tab=stats&days=7` );

		const table = page.getByRole( 'table', { name: 'Events by type' } );
		await expect( table ).toBeVisible();
		await expect( table.locator( 'tbody tr td' ).first() ).toHaveText( /^[\d,]+$/ );
	} );
} );
