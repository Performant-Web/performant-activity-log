import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Settings history with restore (F19, #253): change the Site Title, open its History, restore
// the earlier value, confirm with the keyboard.
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Settings history restore', () => {
	let original = '';

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const settings = await requestUtils.rest( { path: '/wp/v2/settings' } );
		original = ( settings as { title: string } ).title;
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { title: 'a' } } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { title: original } } );
	} );

	test( 'restoring the earlier site title shows both values, then a new row in the history', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'options-general.php' );
		await page.getByRole( 'textbox', { name: 'Site Title' } ).fill( 'b' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await admin.visitAdminPage( 'tools.php?page=perflog' );
		const event = page.locator( 'tr.perflog-event', { hasText: 'Changed setting blogname' } ).first();
		await event.getByRole( 'button', { name: /^Details/ } ).click();
		await event.locator( 'xpath=following-sibling::tr[1]' ).getByRole( 'link', { name: 'History' } ).click();
		await expect( page.getByText( 'History of the setting blogname.' ) ).toBeVisible();
		const before = await page.locator( 'tr.perflog-event' ).count();
		const row = page.locator( 'tr.perflog-event' ).first();
		await row.getByRole( 'button', { name: /^Details/ } ).click();
		const details = row.locator( 'xpath=following-sibling::tr[1]' );
		await expect( details ).toContainText( 'a' );
		await details.getByRole( 'link', { name: 'Restore the earlier value' } ).click();

		const table = page.locator( 'table.diff' );
		await expect( table.locator( '.diff-deletedline' ) ).toContainText( 'b' );
		await expect( table.locator( '.diff-addedline' ) ).toContainText( 'a' );

		// Keyboard only: Tab to Restore, Enter.
		const restore = page.getByRole( 'button', { name: 'Restore', exact: true } );
		for ( let i = 0; i < 200 && ! ( await restore.evaluate( ( el ) => el === document.activeElement ) ); i++ ) {
			await page.keyboard.press( 'Tab' );
		}
		await expect( restore ).toBeFocused();
		await page.keyboard.press( 'Enter' );

		await expect( page.getByText( 'Setting restored.' ) ).toBeVisible();
		await expect( page.locator( 'tr.perflog-event' ) ).toHaveCount( before + 1 );

		await admin.visitAdminPage( 'options-general.php' );
		await expect( page.getByRole( 'textbox', { name: 'Site Title' } ) ).toHaveValue( 'a' );
	} );
} );
