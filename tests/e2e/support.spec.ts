import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Tools → Activity Log → Support (#47): Copy diagnostics in a read-only textarea, with a button that
// copies it. Works without JavaScript and when the clipboard is refused.
const SUPPORT = 'tools.php?page=perflog&tab=support';
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Support tab', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'Copy diagnostics puts the block on the clipboard and says so', async ( { admin, page, context } ) => {
		await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
		await admin.visitAdminPage( 'tools.php?page=perflog' );
		await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Support', exact: true } ).click();
		await expect( page ).toHaveURL( /tab=support/ );

		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		await expect( field ).toHaveAttribute( 'readonly', '' );
		const block = await field.inputValue();
		expect( block ).toContain( '### Performant Activity Log' );

		await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();
		await expect( page.locator( '.perflog-copy-status' ) ).toHaveText( 'Diagnostics copied.' );
		expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( block );
		// For the PR and review: the tab after a copy.
		await page.screenshot( { path: test.info().outputPath( 'support-tab.png' ), fullPage: true } );
	} );

	test( 'with the clipboard refused, the text is selected and the keys are named', async ( { admin, page } ) => {
		await page.addInitScript( () => {
			Object.defineProperty( navigator, 'clipboard', {
				value: { writeText: () => Promise.reject( new DOMException( 'Denied', 'NotAllowedError' ) ) },
			} );
		} );
		await admin.visitAdminPage( SUPPORT );

		await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();
		await expect( page.locator( '.perflog-copy-status' ) ).toHaveText( 'Press Ctrl+C (Cmd+C on a Mac) to copy.' );
		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		await expect( field ).toBeFocused();
		const selected = await field.evaluate( ( el: HTMLTextAreaElement ) => el.selectionEnd - el.selectionStart );
		expect( selected ).toBe( ( await field.inputValue() ).length );
	} );

	test( 'Tab reaches the textarea, then the button', async ( { admin, page } ) => {
		await admin.visitAdminPage( SUPPORT );
		await page.locator( '.nav-tab-active' ).focus();

		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Diagnostics', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toBeFocused();
	} );

	test( 'no new admin menu item: the tab lives under Tools → Activity Log', async ( { admin, page } ) => {
		await admin.visitAdminPage( SUPPORT );
		await expect( page.locator( '#adminmenu a[href*="perflog"]' ) ).toHaveCount( 1 );
	} );
} );

test.describe( 'Support tab without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the textarea holds the block and no button shows', async ( { page } ) => {
		await page.goto( `/wp-admin/${ SUPPORT }` );

		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		await expect( field ).toHaveValue( /### WordPress[\s\S]*### Problems/ );
		await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toHaveCount( 0 );
	} );
} );
