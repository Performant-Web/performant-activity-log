import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { loginEvents } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// Logins and failed logins (#6): a burst of failures from one address for one user is one row with
// a count (SPEC §7, §9). The rows are read with WP-CLI (tests/e2e/fixtures/login-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type AuthRow = { action: string; object_id: string; count: number | null; summary: string };

test.describe( 'Login events', () => {
	// Logged out: this test logs in through the form itself.
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		loginEvents( 'reset' );
	} );

	test( 'five wrong passwords then a good one: one collapsed row and one login', async ( { page } ) => {
		const attempt = ( password: string ) => submitLoginForm( page, 'login_tester', password );

		for ( let i = 1; i <= 5; i++ ) {
			await attempt( `wrong-${ i }` );
			await expect( page.locator( '#login_error' ) ).toBeVisible();
		}
		await attempt( 'LoginTester2026' );
		await expect( page ).not.toHaveURL( /wp-login\.php/ );

		const rows = JSON.parse( loginEvents( 'read' ) ) as AuthRow[];
		const failed = rows.filter( ( row ) => row.action === 'login_failed' );
		const logins = rows.filter( ( row ) => row.action === 'login' );
		expect( failed ).toHaveLength( 1 );
		expect( failed[ 0 ].count ).toBe( 5 );
		expect( failed[ 0 ].summary ).toBe( 'Failed login for login_tester (5 times)' );
		expect( logins ).toHaveLength( 1 );
		expect( logins[ 0 ].object_id ).toBe( failed[ 0 ].object_id );
		expect( JSON.stringify( rows ) ).not.toContain( 'wrong-' );
	} );
} );
