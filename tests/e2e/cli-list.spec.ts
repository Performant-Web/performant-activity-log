import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { loginEvents, performantLogList } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// `wp performant-log list` (#37, SPEC §6 F5) with the real WP-CLI: a login through the form is listed
// by --type=auth as JSON, and WP-CLI's global --user filters it.
const PLUGIN = 'performant-activity-log/performant-activity-log';

type ListRow = { id: string | number; ts: string; user: string; type: string; action: string; object_id: string };

test.describe( 'wp performant-log list', () => {
	// Logged out: this test logs in through the form itself.
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		loginEvents( 'reset' );
	} );

	test( 'a login is listed by --type=auth --format=json', async ( { page } ) => {
		await submitLoginForm( page, 'login_tester', 'LoginTester2026' );
		await expect( page ).not.toHaveURL( /wp-login\.php/ );

		const rows = JSON.parse( performantLogList( [ '--type=auth', '--format=json' ] ) ) as ListRow[];
		const logins = rows.filter( ( row ) => row.action === 'login' );
		expect( logins ).toHaveLength( 1 );
		expect( logins[ 0 ].type ).toBe( 'auth' );
		expect( logins[ 0 ].user ).toBe( 'login_tester' );
		expect( logins[ 0 ].ts ).toMatch( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/ );
		expect( Object.keys( logins[ 0 ] ) ).toEqual( [ 'id', 'ts', 'user', 'type', 'action', 'object_type', 'object_id', 'summary', 'ip' ] );

		const own = JSON.parse( performantLogList( [ '--user=login_tester', '--type=auth', '--format=json' ] ) ) as ListRow[];
		expect( own.map( ( row ) => row.action ) ).toEqual( [ 'login' ] );
		expect( JSON.parse( performantLogList( [ '--user=1', '--type=auth', '--format=json' ] ) ) ).toEqual( [] );
	} );
} );
