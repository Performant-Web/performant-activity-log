import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { loginEvents } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// "My activity" on the user's own profile (#36, SPEC §6 F4, §10): a subscriber sees the login they
// just made, and still cannot open the log screen.
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'My activity on the profile', () => {
	// Logged out: this test logs in through the form itself, as the subscriber login_tester.
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		loginEvents( 'reset' );
	} );

	test( 'a subscriber sees their login; the log screen stays closed to them', async ( { page } ) => {
		await submitLoginForm( page, 'login_tester', 'LoginTester2026' );
		await expect( page ).not.toHaveURL( /wp-login\.php/ );

		await page.goto( '/wp-admin/profile.php' );
		await expect( page.getByRole( 'heading', { name: 'My activity' } ) ).toBeVisible();
		const rows = page.locator( 'table.perflog-profile tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first().locator( '.column-what' ) ).toHaveText( 'Logged in' );
		await expect( rows.first().locator( 'time' ) ).toHaveAttribute( 'datetime', /^\d{4}-\d{2}-\d{2}T/ );
		await expect( page.getByText( 'Showing 1 of 1' ) ).toBeVisible();
		await expect( page.locator( '#perflog-my-activity ~ p a[href*="page=perflog"]' ) ).toHaveCount( 0 );

		const response = await page.goto( '/wp-admin/tools.php?page=perflog' );
		expect( response?.status() ).toBe( 403 );
	} );
} );
