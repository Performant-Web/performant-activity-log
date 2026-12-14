import { request as playwrightRequest, type APIRequestContext } from '@playwright/test';
import { test, expect, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { armWriteOnceCron, perfHarness, perfPeek, perfSamples, performantLogList, runDueCron, writeOnceFixture } from '../utils/debug-log';

// Org pain suite, write-once (SPEC §5 Must never 2 and §8, #82): the other half of frontend-zero.
// A request that records an event adds exactly one query, the INSERT at shutdown, on each kind of
// request Must never 2 names: a front-end request, a REST request and a WP-Cron request. Measured
// by the test-only harness (tests/e2e/fixtures/perf-mu-plugin.php) with the plugin inactive and
// active in alternating rounds; tests/e2e/fixtures/write-once.php records the front-end and cron
// events. The added time is printed, not asserted: frontend-zero.spec.ts holds the 2 ms budget.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const ROUNDS = 10;
const ADDED_QUERIES = 1;

type Kind = 'front end' | 'REST' | 'cron';
const KINDS: Kind[] = [ 'front end', 'REST', 'cron' ];
type Sample = { queries: number; total_ms: number };
type Samples = Record< Kind, Sample[] >;
type Clients = { visitor: APIRequestContext; admin: APIRequestContext; nonce: string; postId: number; lock: string };

const MEASURED = { 'X-Perflog-Perf': '1' };

function median( values: number[] ): number {
	const sorted = [ ...values ].sort( ( a, b ) => a - b );
	const middle = Math.floor( sorted.length / 2 );
	return sorted.length % 2 ? sorted[ middle ] : ( sorted[ middle - 1 ] + sorted[ middle ] ) / 2;
}

/** The kind of a measured request from its URI; warm-up requests carry `warm=1` and are dropped. */
function kindOf( uri: string ): Kind | null {
	if ( uri.includes( 'warm=1' ) ) {
		return null;
	}
	if ( uri.includes( 'perflog_write_once' ) ) {
		return 'front end';
	}
	if ( uri.includes( 'rest_route' ) ) {
		return 'REST';
	}
	return uri.startsWith( '/wp-cron.php' ) ? 'cron' : null;
}

/** wp-cron.php answers before it runs the events: wait until the harness has its sample. */
async function waitForCronSamples( count: number ): Promise< void > {
	await expect
		.poll( () => Object.entries( perfPeek() ).filter( ( [ uri ] ) => uri.startsWith( '/wp-cron.php' ) ).reduce( ( sum, [ , rows ] ) => sum + rows.length, 0 ), {
			message: 'the cron request finished',
			timeout: 15_000,
		} )
		.toBe( count );
}

/** One request of each kind that records one event (with the plugin active): `warm` ones are not counted. */
async function requestEach( clients: Clients, label: string, warm: boolean ): Promise< void > {
	const marker = warm ? '&warm=1' : '';
	const front = await clients.visitor.get( `/?perflog_write_once=1${ marker }`, { headers: MEASURED, maxRedirects: 0 } );
	expect( front.status(), 'the front-end request' ).toBe( 200 );

	const rest = await clients.admin.post( `/?rest_route=/wp/v2/posts/${ clients.postId }${ marker }`, {
		headers: { ...MEASURED, 'X-WP-Nonce': clients.nonce },
		data: { title: `Write once ${ label }` },
	} );
	expect( rest.status(), 'the REST request' ).toBe( 200 );

	armWriteOnceCron( clients.lock );
	const cron = await clients.visitor.get( `/wp-cron.php?doing_wp_cron=${ clients.lock }${ marker }`, { headers: MEASURED } );
	expect( cron.status(), 'the cron request' ).toBe( 200 );
	await waitForCronSamples( warm ? 1 : 2 );
}

/** With the plugin in `status`, one warm-up and one measured request of each kind; their samples go into `into`. */
async function round( requestUtils: RequestUtils, clients: Clients, status: 'active' | 'inactive', index: number, into: Samples ) {
	await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status } } );
	perfSamples();
	await requestEach( clients, `${ status } ${ index } warm-up`, true );
	await requestEach( clients, `${ status } ${ index }`, false );
	for ( const [ uri, rows ] of Object.entries( perfSamples() ) ) {
		const kind = kindOf( uri );
		if ( kind ) {
			into[ kind ].push( ...rows );
		}
	}
}

/** Rows in the log of one type and action (the plugin must be active). */
function logged( type: string, action: string ): number {
	const rows = JSON.parse( performantLogList( [ `--type=${ type }`, '--limit=0', '--format=json' ] ) ) as { action: string }[];
	return rows.filter( ( row ) => row.action === action ).length;
}

const EVENTS: Record< Kind, [ string, string ] > = {
	'front end': [ 'test', 'write_once' ],
	REST: [ 'content', 'edited' ],
	cron: [ 'test', 'write_once_cron' ],
};

test.describe( 'Org pain suite: a request that records adds one INSERT', () => {
	test.describe.configure( { timeout: 600_000 } );

	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const post = await requestUtils.createPost( { title: 'Write once', content: 'Measured.', status: 'draft' } );
		postId = post.id;
		runDueCron();
		writeOnceFixture( 'on' );
		perfHarness( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		perfHarness( 'off' );
		writeOnceFixture( 'off' );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'front end, REST and cron: +1 query each, medians of 10 rounds, and the event is stored', async ( { requestUtils, baseURL } ) => {
		// The front end and cron as an anonymous visitor (no cookies); REST as the administrator.
		const visitor = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const admin = await playwrightRequest.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
		const nonce = ( await ( await admin.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text() ).trim();
		expect( nonce, 'a REST nonce for the administrator' ).toMatch( /^[0-9a-f]{10}$/ );
		const clients: Clients = { visitor, admin, nonce, postId, lock: `${ Math.floor( Date.now() / 1000 ) }.0000000000000000000000` };

		const before = Object.fromEntries( KINDS.map( ( kind ) => [ kind, logged( ...EVENTS[ kind ] ) ] ) ) as Record< Kind, number >;
		const off: Samples = { 'front end': [], REST: [], cron: [] };
		const on: Samples = { 'front end': [], REST: [], cron: [] };
		for ( let index = 0; index < ROUNDS; index++ ) {
			await round( requestUtils, clients, 'inactive', index, off );
			await round( requestUtils, clients, 'active', index, on );
		}
		await visitor.dispose();
		await admin.dispose();

		console.table(
			KINDS.map( ( kind ) => ( {
				request: kind,
				queries: `${ median( off[ kind ].map( ( row ) => row.queries ) ) } → ${ median( on[ kind ].map( ( row ) => row.queries ) ) }`,
				ms: `${ median( off[ kind ].map( ( row ) => row.total_ms ) ).toFixed( 2 ) } → ${ median( on[ kind ].map( ( row ) => row.total_ms ) ).toFixed( 2 ) }`,
			} ) )
		);
		for ( const kind of KINDS ) {
			expect.soft( off[ kind ].length, `inactive samples for the ${ kind } request` ).toBe( ROUNDS );
			expect.soft( on[ kind ].length, `active samples for the ${ kind } request` ).toBe( ROUNDS );
			const added = median( on[ kind ].map( ( row ) => row.queries ) ) - median( off[ kind ].map( ( row ) => row.queries ) );
			expect.soft( added, `added queries on the ${ kind } request (SPEC §5.2, §8: one INSERT)` ).toBe( ADDED_QUERIES );
			// Each active round makes two such requests (the warm-up and the measured one); inactive ones record nothing.
			expect.soft( logged( ...EVENTS[ kind ] ) - before[ kind ], `${ EVENTS[ kind ].join( '/' ) } events stored by the ${ kind } request` ).toBe( 2 * ROUNDS );
		}
	} );
} );
