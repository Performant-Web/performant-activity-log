import { randomBytes } from 'node:crypto';
import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { eventsTable, logEvents, resetSettings, roleAccount, securityProbe, storedSettings } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §10, #42): every entry point of ours that reads the log
// or changes something refuses anonymous users, subscribers and requests without a valid nonce, and
// nothing changes. The entry points are the log screen, Repair, the settings save, Dismiss on the
// failed-write notice, Export (#200, a GET that downloads the view), the settings restore (#253) and
// the read-only REST routes for events (F18, #296); the first test
// fails when one is added (a REST route, an admin-ajax or admin-post action), until it is added here.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes and gives a user's own nonce.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const SCREEN = '/wp-admin/tools.php?page=perflog';
const REPAIR = 'perflog_repair';
const SAVE = 'perflog_save_settings';
const DISMISS = 'perflog_dismiss_write_error';
const EXPORT = 'perflog_export';
const RESTORE = 'perflog_restore_setting';
// The restore's nonce is for one event (`perflog_restore_setting_<id>`); id 0 names no event, so nothing can change.
const RESTORE_NONCE_ACTION = `${ RESTORE }_0`;
const NOT_ALLOWED = 'Sorry, you are not allowed to do that.';
const EXPIRED = 'The link you followed has expired.';
// Text of the seeded events (tests/e2e/fixtures/log-events.php): none may show in a refused answer.
const EVENT_TEXT = [ 'Changed the site title', 'Updated “Post', 'Activated Akismet' ];
// The REST routes of ours (F18): the namespace index and the two read routes. All read-only.
const REST_ROUTES = [ '/performant-log/v1', '/performant-log/v1/events', '/performant-log/v1/events/(?P<id>\\d+)' ];
const REST_EVENTS = '/wp-json/performant-log/v1/events';
const REST_EVENT = `${ REST_EVENTS }/1`;
const ATTEMPT = { retention_days: '7', max_rows: '2000' };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

async function probe( request: APIRequestContext, nonceFor = '' ): Promise< Probe > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceFor }` );
	expect( response.status(), 'the security probe answers' ).toBe( 200 );
	return ( await response.json() ) as Probe;
}

/** GET a REST route as the request's user; the nonce (core's `wp_rest`) is sent as the REST client does. None when `nonce` is null. */
function restGet( request: APIRequestContext, path: string, nonce: string | null ) {
	return request.get( path, { headers: null === nonce ? {} : { 'X-WP-Nonce': nonce }, maxRedirects: 0 } );
}

/** POST to admin-post.php as the request's user, without following the redirect. No nonce when `nonce` is null. */
function adminPost( request: APIRequestContext, action: string, nonce: string | null ) {
	const form: Record< string, string > = { action, ...ATTEMPT };
	if ( null !== nonce ) {
		form._wpnonce = nonce;
	}
	return request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
}

/** GET Export CSV from admin-post.php as the request's user, as the button's link does. No nonce when `nonce` is null. */
function exportGet( request: APIRequestContext, nonce: string | null ) {
	const params: Record< string, string > = { action: EXPORT, format: 'csv' };
	if ( null !== nonce ) {
		params._wpnonce = nonce;
	}
	return request.get( '/wp-admin/admin-post.php', { params, maxRedirects: 0 } );
}

function expectNoEvents( body: string ): void {
	for ( const text of EVENT_TEXT ) {
		expect( body, 'no event text in a refused answer' ).not.toContain( text );
	}
}

test.describe( 'Org pain suite: our entry points refuse callers without the right', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		securityProbe( 'on' );
	} );

	test.beforeEach( () => {
		logEvents( 'seed' );
		resetSettings();
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		logEvents( 'seed' );
		resetSettings();
	} );

	test.describe( 'as the administrator', () => {
		test( 'the entry points are the seven this spec checks', async ( { page } ) => {
			const found = await probe( page.request );
			expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST_ROUTES );
			expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( [] );
			expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( [
				`admin_post_${ DISMISS }`,
				`admin_post_${ EXPORT }`,
				`admin_post_${ REPAIR }`,
				`admin_post_${ RESTORE }`,
				`admin_post_${ SAVE }`,
			] );
		} );

		test( 'REST: the events are read, and nothing is writable', async ( { page } ) => {
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			const read = await restGet( page.request, REST_EVENTS, nonce );
			expect( read.status() ).toBe( 200 );
			expect( await read.text() ).toContain( EVENT_TEXT[ 0 ] );
			for ( const method of [ 'post', 'put', 'patch', 'delete' ] as const ) {
				const response = await page.request[ method ]( REST_EVENTS, { headers: { 'X-WP-Nonce': nonce }, data: { summary: 'forged' } } );
				expect( response.status(), `${ method } on the events route` ).toBe( 404 );
			}
		} );

		test( 'the log screen shows the events: the refusals below are not an empty log', async ( { page } ) => {
			const response = await page.request.get( SCREEN );
			expect( response.status() ).toBe( 200 );
			expect( await response.text() ).toContain( EVENT_TEXT[ 0 ] );
		} );

		test( 'Repair without a nonce, or with a wrong one: 403, the table stays dropped', async ( { page } ) => {
			logEvents( 'drop' );
			for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
				const response = await adminPost( page.request, REPAIR, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				expect( await response.text() ).toContain( EXPIRED );
				expect( eventsTable() ).toBe( 'no' );
			}
			// The same request with the nonce does repair: the refusals above are the nonce's.
			const response = await adminPost( page.request, REPAIR, ( await probe( page.request, REPAIR ) ).nonce );
			expect( response.status() ).toBe( 302 );
			expect( eventsTable() ).toBe( 'yes' );
		} );

		test( 'the settings save without a nonce, or with a wrong one: 403, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
				const response = await adminPost( page.request, SAVE, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				expect( await response.text() ).toContain( EXPIRED );
				expect( storedSettings() ).toBe( before );
			}
			const response = await adminPost( page.request, SAVE, ( await probe( page.request, SAVE ) ).nonce );
			expect( response.status() ).toBe( 302 );
			expect( storedSettings() ).toContain( '"retention_days":7' );
		} );

		test( 'the settings restore without a nonce, or with a wrong one: 403, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
				const response = await adminPost( page.request, RESTORE, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				expect( await response.text() ).toContain( EXPIRED );
				expect( storedSettings() ).toBe( before );
			}
		} );

		test( 'Dismiss without a nonce, or with a wrong one: 403, the failed write stays', async ( { page } ) => {
			logEvents( 'fail' );
			for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
				const response = await adminPost( page.request, DISMISS, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				expect( await response.text() ).toContain( EXPIRED );
				expect( logEvents( 'error' ).trim() ).toBe( 'yes' );
			}
			const response = await adminPost( page.request, DISMISS, ( await probe( page.request, DISMISS ) ).nonce );
			expect( response.status() ).toBe( 302 );
			expect( logEvents( 'error' ).trim() ).toBe( 'no' );
		} );

		test( 'Export without a nonce, or with a wrong one: 403, no event', async ( { page } ) => {
			for ( const nonce of [ null, '', 'a1b2c3d4e5' ] ) {
				const response = await exportGet( page.request, nonce );
				expect( response.status(), `nonce ${ JSON.stringify( nonce ) }` ).toBe( 403 );
				const body = await response.text();
				expect( body ).toContain( EXPIRED );
				expectNoEvents( body );
			}
			// The same request with the nonce sends the file: the refusals above are the nonce's.
			const response = await exportGet( page.request, ( await probe( page.request, EXPORT ) ).nonce );
			expect( response.status() ).toBe( 200 );
			expect( await response.text() ).toContain( EVENT_TEXT[ 0 ] );
		} );
	} );

	test.describe( 'as a subscriber', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );
		const login = 'perflog_e2e_subscriber';
		const password = `E2e${ randomBytes( 16 ).toString( 'hex' ) }`;

		test.beforeAll( () => {
			try {
				roleAccount( 'delete', login );
			} catch {
				// Not there: the usual case.
			}
			roleAccount( 'create', login, 'subscriber', password );
		} );

		test.afterAll( () => {
			roleAccount( 'delete', login );
		} );

		test.beforeEach( async ( { page } ) => {
			await submitLoginForm( page, login, password );
		} );

		test( 'the log screen: 403 and no event', async ( { page } ) => {
			const response = await page.request.get( SCREEN );
			expect( response.status() ).toBe( 403 );
			const body = await response.text();
			expect( body ).toContain( 'Sorry, you are not allowed to access this page.' );
			expectNoEvents( body );
		} );

		test( 'Repair, even with the subscriber\'s own valid nonce: 403, the table stays dropped', async ( { page } ) => {
			logEvents( 'drop' );
			const response = await adminPost( page.request, REPAIR, ( await probe( page.request, REPAIR ) ).nonce );
			expect( response.status() ).toBe( 403 );
			expect( await response.text() ).toContain( NOT_ALLOWED );
			expect( eventsTable() ).toBe( 'no' );
		} );

		test( 'the settings save, even with the subscriber\'s own valid nonce: 403, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			const response = await adminPost( page.request, SAVE, ( await probe( page.request, SAVE ) ).nonce );
			expect( response.status() ).toBe( 403 );
			expect( await response.text() ).toContain( NOT_ALLOWED );
			expect( storedSettings() ).toBe( before );
		} );

		test( 'the settings restore, even with the subscriber\'s own valid nonce: 403, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			const response = await adminPost( page.request, RESTORE, ( await probe( page.request, RESTORE_NONCE_ACTION ) ).nonce );
			expect( response.status() ).toBe( 403 );
			expect( await response.text() ).toContain( NOT_ALLOWED );
			expect( storedSettings() ).toBe( before );
		} );

		test( 'Dismiss, even with the subscriber\'s own valid nonce: 403, the failed write stays', async ( { page } ) => {
			logEvents( 'fail' );
			const response = await adminPost( page.request, DISMISS, ( await probe( page.request, DISMISS ) ).nonce );
			expect( response.status() ).toBe( 403 );
			expect( await response.text() ).toContain( NOT_ALLOWED );
			expect( logEvents( 'error' ).trim() ).toBe( 'yes' );
		} );

		test( 'Export, even with the subscriber\'s own valid nonce: 403, no event', async ( { page } ) => {
			const response = await exportGet( page.request, ( await probe( page.request, EXPORT ) ).nonce );
			expect( response.status() ).toBe( 403 );
			const body = await response.text();
			expect( body ).toContain( NOT_ALLOWED );
			expectNoEvents( body );
		} );

		test( 'REST, with the subscriber\'s own valid nonce: 403 for the list and for one event, no event', async ( { page } ) => {
			const nonce = ( await probe( page.request, 'wp_rest' ) ).nonce;
			for ( const path of [ REST_EVENTS, REST_EVENT ] ) {
				const response = await restGet( page.request, path, nonce );
				expect( response.status(), path ).toBe( 403 );
				expectNoEvents( await response.text() );
			}
		} );
	} );

	test.describe( 'anonymous', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test( 'the log screen: sent to the login screen, no event', async ( { page } ) => {
			const response = await page.request.get( SCREEN, { maxRedirects: 0 } );
			expect( response.status() ).toBe( 302 );
			expect( response.headers().location ).toContain( '/wp-login.php' );
			expectNoEvents( await response.text() );
		} );

		// We register no admin_post_nopriv_ action (the first test checks), so WordPress answers 400.
		test( 'Repair: refused, the table stays dropped', async ( { page } ) => {
			logEvents( 'drop' );
			const response = await adminPost( page.request, REPAIR, null );
			expect( response.status() ).toBe( 400 );
			expect( eventsTable() ).toBe( 'no' );
		} );

		test( 'the settings save: refused, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			const response = await adminPost( page.request, SAVE, null );
			expect( response.status() ).toBe( 400 );
			expect( storedSettings() ).toBe( before );
		} );

		test( 'the settings restore: refused, the settings unchanged', async ( { page } ) => {
			const before = storedSettings();
			const response = await adminPost( page.request, RESTORE, null );
			expect( response.status() ).toBe( 400 );
			expect( storedSettings() ).toBe( before );
		} );

		test( 'Dismiss: refused, the failed write stays', async ( { page } ) => {
			logEvents( 'fail' );
			const response = await adminPost( page.request, DISMISS, null );
			expect( response.status() ).toBe( 400 );
			expect( logEvents( 'error' ).trim() ).toBe( 'yes' );
		} );

		test( 'Export: refused, no event', async ( { page } ) => {
			const response = await exportGet( page.request, null );
			expect( response.status() ).toBe( 400 );
			expectNoEvents( await response.text() );
		} );

		test( 'REST: 401 for the list and for one event, no event', async ( { page } ) => {
			for ( const path of [ REST_EVENTS, REST_EVENT ] ) {
				const response = await restGet( page.request, path, null );
				expect( response.status(), path ).toBe( 401 );
				expectNoEvents( await response.text() );
			}
		} );
	} );
} );
