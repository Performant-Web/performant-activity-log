import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { logEvents, resetSettings } from './utils/debug-log';

// The Dashboard's "Recent activity" widget (#31): off by default, switched on in Settings.
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const PLUGIN = 'performant-activity-log/performant-activity-log';
const SWITCH = 'Show recent activity on the Dashboard';

test.describe( 'Dashboard widget', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		resetSettings();
	} );

	test.afterEach( () => {
		resetSettings();
	} );

	test( 'off by default; switched on it shows the newest event; switched off it is gone', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( '#perflog_recent_activity' ) ).toHaveCount( 0 );

		await admin.visitAdminPage( SETTINGS );
		const toggle = page.getByLabel( SWITCH );
		await expect( toggle ).not.toBeChecked();
		await toggle.check();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( page.getByLabel( SWITCH ) ).toBeChecked();

		// Seeded after the save, so the newest event is the fixture's, whatever the save recorded.
		logEvents( 'seed' );
		await admin.visitAdminPage( 'index.php' );
		const widget = page.locator( '#perflog_recent_activity' );
		await expect( widget.getByRole( 'heading', { name: 'Recent activity' } ) ).toBeVisible();
		await expect( widget.locator( 'li' ) ).toHaveCount( 5 );
		await expect( widget.locator( 'li' ).first() ).toContainText( 'editor_jo: Changed the site title' );
		await expect( widget.getByRole( 'link', { name: 'View the full log' } ) ).toHaveAttribute( 'href', /tools\.php\?page=perflog/ );

		await admin.visitAdminPage( SETTINGS );
		await page.getByLabel( SWITCH ).uncheck();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( page.getByLabel( SWITCH ) ).not.toBeChecked();

		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( '#perflog_recent_activity' ) ).toHaveCount( 0 );
	} );
} );
