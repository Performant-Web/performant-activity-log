import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { loginEvents, resetSettings } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// The "IP addresses" setting (#33, SPEC F4): choose Anonymised on the Settings tab, then a new login
// is stored with its network only (the /24 of an IPv4 address). Rows are read with WP-CLI
// (tests/e2e/fixtures/login-events.php).
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const PLUGIN = 'performant-activity-log/performant-activity-log';

type AuthRow = { action: string; ip: string };

test.describe( 'IP addresses setting', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		resetSettings();
		loginEvents( 'reset' );
	} );

	test.afterEach( () => {
		resetSettings();
	} );

	test( 'choose Anonymised, log out and in: the new login row keeps the network only', async ( { admin, page, browser } ) => {
		await admin.visitAdminPage( SETTINGS );
		const full = page.getByRole( 'radio', { name: 'Store in full (default)' } );
		await expect( full ).toBeChecked();
		await expect( page.getByText( 'Events already in the log keep their addresses until they are pruned or erased.' ) ).toBeVisible();

		await page.getByRole( 'radio', { name: /Anonymise/ } ).check();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		await expect( page.getByRole( 'radio', { name: /Anonymise/ } ) ).toBeChecked();

		// Logged out: a fresh browser context with no cookies.
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		await submitLoginForm( visitor, 'login_tester', 'LoginTester2026' );
		await expect( visitor ).not.toHaveURL( /wp-login\.php/ );
		await context.close();

		const logins = ( JSON.parse( loginEvents( 'read' ) ) as AuthRow[] ).filter( ( row ) => row.action === 'login' );
		expect( logins ).toHaveLength( 1 );
		expect( logins[ 0 ].ip ).toMatch( /^\d{1,3}\.\d{1,3}\.\d{1,3}\.0$/ );
	} );
} );
