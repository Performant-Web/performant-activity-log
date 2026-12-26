import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { performantLogList, resetSettings, wpCli } from './utils/debug-log';

// Tools → Activity Log → Settings (#30): the retention fields, saved with WordPress's notice, on a
// tab of the log screen, not a new menu item.
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Settings screen', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		resetSettings();
	} );

	test.afterEach( () => {
		resetSettings();
	} );

	test( 'change the days to 30 and save: the notice shows and the value is kept', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php?page=perflog' );
		await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Settings', exact: true } ).click();
		await expect( page ).toHaveURL( /tab=settings/ );

		const days = page.getByLabel( 'Keep events for', { exact: true } );
		await expect( days ).toHaveValue( '60' );
		await expect( page.getByLabel( 'Keep at most', { exact: true } ) ).toHaveValue( '10000' );
		await expect( page.getByText( 'A daily clean-up removes events older than this' ) ).toBeVisible();

		await days.fill( '30' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( days ).toHaveValue( '30' );

		await page.reload();
		await expect( page.getByLabel( 'Keep events for', { exact: true } ) ).toHaveValue( '30' );
		await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );

		// The weekly summary (F8): off with no address until the owner turns it on.
		const summary = page.getByLabel( 'Email a weekly summary of the log' );
		const sendTo = page.getByLabel( 'Send to', { exact: true } );
		await expect( summary ).not.toBeChecked();
		await expect( sendTo ).toHaveValue( '' );
		await summary.check();
		await sendTo.fill( 'owner@example.org' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( summary ).toBeChecked();
		await expect( sendTo ).toHaveValue( 'owner@example.org' );
	} );

	test( 'Tab reaches each field and the button, in order', async ( { admin, page } ) => {
		await admin.visitAdminPage( SETTINGS );
		await page.locator( '.nav-tab-active' ).focus();

		// The Support tab (#47) comes after Settings.
		await page.keyboard.press( 'Tab' );
		await expect( page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Support', exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Keep events for', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Keep at most', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Show recent activity on the Dashboard' ) ).toBeFocused();
		// A radio group is one Tab stop: its checked choice.
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'radio', { name: 'Store in full (default)' } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Ignored settings', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Only record these settings', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Email a weekly summary of the log' ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Send to', { exact: true } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByLabel( 'Keep the activity log when the plugin is deleted' ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'button', { name: 'Save Changes' } ) ).toBeFocused();
	} );

	test( 'a name added to Ignored settings is not logged when that option changes (#49)', async ( { admin, page } ) => {
		// Names unique to this run, so events from an earlier run cannot answer for this one.
		const run = String( Date.now() );
		const ignored = `e2e_ignored_${ run }`;
		const kept = `e2e_kept_${ run }`;

		await admin.visitAdminPage( SETTINGS );
		await expect( page.getByText( 'Always ignored' ) ).toContainText( '_transient_*' );
		await page.getByLabel( 'Ignored settings', { exact: true } ).fill( 'e2e_ignored_*' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( page.getByLabel( 'Ignored settings', { exact: true } ) ).toHaveValue( 'e2e_ignored_*' );

		try {
			wpCli( `option update ${ ignored } one` );
			wpCli( `option update ${ kept } one` );

			const rows = JSON.parse( performantLogList( [ '--type=setting', '--format=json' ] ) ) as { object_id: string }[];
			const names = rows.map( ( row ) => row.object_id );
			expect( names ).toContain( kept );
			expect( names ).not.toContain( ignored );
		} finally {
			wpCli( `option delete ${ ignored } ${ kept }` );
		}
	} );

	test( 'no new admin menu item: the tab lives under Tools → Activity Log', async ( { admin, page } ) => {
		await admin.visitAdminPage( SETTINGS );
		const ours = page.locator( '#adminmenu a[href*="page=perflog"]' );
		await expect( ours ).toHaveCount( 1 );
		await expect( ours ).toHaveAttribute( 'href', 'tools.php?page=perflog' );
		await expect( page.locator( '#adminmenu a[href*="perflog"]' ) ).toHaveCount( 1 );
	} );
} );
