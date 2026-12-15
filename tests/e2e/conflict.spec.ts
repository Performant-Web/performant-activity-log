import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { request as playwrightRequest, type Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, contentEvents, loginEvents, ourLogLines, performantLogList, readDebugLog, wpCli } from './utils/debug-log';

// Conflict suite (#101, STANDARDS §7.4, QUALITY §2): the main recording flows and our screens with the
// common plugins active alongside ours. The set is performant-cron-manager's (its SPEC §11), so the
// org's conflict sets stay alike. They are installed from WordPress.org (latest stable) before the
// tests and deactivated and deleted after them, however the spec ends; a site that can't reach
// WordPress.org skips the spec. A check that fails because of our code gets its own issue and is
// marked test.fixme with that issue's number; another plugin's own notices don't fail us.
//
// WP-CLI runs with the seven skipped (a config file through WP_CLI_CONFIG_PATH): what they print or do
// when loaded under WP-CLI is theirs, and the fixtures read our rows as JSON. Ours still loads, so an
// activation from WP-CLI is still recorded; the web requests run with all of them.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const OTHERS = [ 'query-monitor', 'litespeed-cache', 'wp-mail-smtp', 'wordfence', 'jetpack', 'elementor', 'wordpress-seo' ];
const OVERFLOWS = [ 'litespeed-cache' ];
const SCREEN = '/wp-admin/tools.php?page=perflog';
const TABS = { Log: SCREEN, Settings: `${ SCREEN }&tab=settings` };
const ADMIN_SCREENS = [ 'index.php', 'edit.php', 'plugins.php' ];
// Admin loads with all seven active can wait on their own calls home (slow, or timing out offline).
const SLOW = 60_000;

type ListRow = { id: string | number; type: string; action: string; object_type: string; object_id: string; summary: string };
type ContentRow = { action: string; data: { diff: Record< string, { old: string; new: string } > } };
type AuthRow = { action: string; object_id: string; count: number | null };

const listed = ( ...options: string[] ) =>
	JSON.parse( performantLogList( [ ...options, '--limit=0', '--format=json' ] ) || '[]' ) as ListRow[];

/** WP-CLI from this worker with the seven skipped, or as before. */
function skipOthersInCli( on: boolean ): void {
	if ( ! on ) {
		delete process.env.WP_CLI_CONFIG_PATH;
		return;
	}
	const file = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'perflog-conflict-' ) ), 'config.yml' );
	fs.writeFileSync( file, `skip-plugins: ${ OTHERS.join( ',' ) }\n` );
	fs.chmodSync( path.dirname( file ), 0o755 );
	fs.chmodSync( file, 0o644 );
	process.env.WP_CLI_CONFIG_PATH = file;
}

/** Deactivate and delete the seven; the ones that weren't there are skipped by WP-CLI. */
function removeOthers(): void {
	wpCli( `plugin deactivate ${ OTHERS.join( ' ' ) }` );
	wpCli( `plugin delete ${ OTHERS.join( ' ' ) }` );
}

type SiteState = { options: string[]; hooks: string[] };

/** The site's option names and scheduled cron hooks (names WP-CLI prints, shell-safe ones only). */
function siteState(): SiteState {
	const names = ( out: string ) => out.split( '\n' ).map( ( name ) => name.trim() ).filter( ( name ) => /^[\w.:\/-]+$/.test( name ) );
	return { options: names( wpCli( 'option list --field=option_name' ) ), hooks: names( wpCli( 'cron event list --field=hook' ) ) };
}

/**
 * Delete the options and cron events added since `before` (ours excepted): deleting the seven
 * leaves their settings and schedules behind, and the specs after this one need the site as it was.
 */
function removeLeftovers( before: SiteState ): void {
	const now = siteState();
	const options = now.options.filter( ( name ) => ! before.options.includes( name ) && ! name.startsWith( 'perflog_' ) );
	const hooks = [ ...new Set( now.hooks.filter( ( hook ) => ! before.hooks.includes( hook ) ) ) ];
	const quoted = ( names: string[] ) => names.map( ( name ) => `'${ name }'` ).join( ' ' );
	if ( options.length ) {
		wpCli( `option delete ${ quoted( options ) }` );
	}
	if ( hooks.length ) {
		wpCli( `cron event delete ${ quoted( hooks ) }` );
	}
}

/** Which of the seven are installed, by slug. */
function installed(): string[] {
	return wpCli( 'plugin list --field=name' ).split( '\n' ).map( ( name ) => name.trim() ).filter( ( name ) => OTHERS.includes( name ) );
}

/**
 * Open a screen of ours. A plugin's first admin load after activation may redirect to its own
 * welcome screen (Elementor, WP Mail SMTP, Yoast): open ours again until it stays.
 */
async function openOurs( page: Page, path: string ): Promise< number | undefined > {
	let status: number | undefined;
	for ( let i = 0; i < 5; i++ ) {
		status = ( await page.goto( path, { timeout: SLOW } ) )?.status();
		if ( page.url().includes( 'page=perflog' ) ) {
			break;
		}
	}
	return status;
}

/** One wrong password through wp-login.php; Wordfence's login form may check it with Ajax first. */
async function failLogin( page: Page, password: string ): Promise< void > {
	await page.goto( '/wp-login.php' );
	await page.waitForFunction( () => [ 'user_login', 'user_pass' ].includes( document.activeElement?.id ?? '' ) );
	await page.locator( '#user_login' ).fill( 'login_tester' );
	await page.locator( '#user_pass' ).fill( password );
	const posted = page.waitForResponse(
		( response ) => response.request().method() === 'POST' && /wp-login\.php|admin-ajax\.php/.test( response.url() )
	);
	await page.locator( '#wp-submit' ).click( { noWaitAfter: true } );
	await posted;
	await expect( page.locator( '#login_error' ) ).toBeVisible( { timeout: SLOW } );
}

test.describe( 'Conflict: the common plugins active alongside', () => {
	let before: SiteState | undefined;

	test.beforeAll( async ( { requestUtils } ) => {
		test.setTimeout( 400_000 );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		skipOthersInCli( true );
		removeOthers();
		before = siteState();
		contentEvents( 'reset' );
		clearDebugLog();
		for ( const slug of OTHERS ) {
			wpCli( `plugin install ${ slug } --activate` );
		}
		const versions: Record< string, string > = {};
		for ( const line of wpCli( 'plugin list --status=active --fields=name,version --format=csv' ).split( '\n' ) ) {
			const [ name, version ] = line.trim().split( ',' );
			if ( OTHERS.includes( name ) ) {
				versions[ name ] = version ?? '';
			}
		}
		console.table( OTHERS.map( ( slug ) => ( { plugin: slug, version: versions[ slug ] ?? 'not installed' } ) ) );
		const missing = OTHERS.filter( ( slug ) => ! ( slug in versions ) );
		if ( missing.length ) {
			removeOthers();
			removeLeftovers( before );
			skipOthersInCli( false );
		}
		test.skip( missing.length > 0, `Not installed: ${ missing.join( ', ' ) }. The site cannot reach downloads.wordpress.org?` );
	} );

	test.afterAll( () => {
		test.setTimeout( 120_000 );
		removeOthers();
		const left = installed();
		if ( before ) {
			removeLeftovers( before );
		}
		skipOthersInCli( false );
		expect( left, 'wp plugin list after the spec' ).toEqual( [] );
	} );

	for ( const slug of OTHERS ) {
		// #115: on a fresh site LiteSpeed Cache adds over 100 options while it activates, and the
		// per-request cap (Recorder::MAX_EVENTS) drops its activated event into the overflow row.
		const check = OVERFLOWS.includes( slug ) ? test.fixme : test;
		check( `activating ${ slug } recorded one plugin activated event`, () => {
			const activated = listed( '--type=plugin' ).filter( ( row ) => row.action === 'activated' && row.object_id.startsWith( `${ slug }/` ) );
			expect( activated, `activated events for ${ slug }` ).toHaveLength( 1 );
		} );
	}

	test( 'activating them recorded no plugin event twice', () => {
		const keys = listed( '--type=plugin' ).map( ( row ) => `${ row.action } ${ row.object_id }` );
		expect( keys.filter( ( key, i ) => keys.indexOf( key ) !== i ), 'plugin events recorded twice' ).toEqual( [] );
	} );

	test( 'the Log and Settings tabs load with no notice of ours and no console error from our script', async ( { page } ) => {
		test.slow();
		const errors: string[] = [];
		page.on( 'console', ( message ) => {
			if ( message.type() === 'error' && message.location().url.includes( 'performant-activity-log' ) ) {
				errors.push( message.text() );
			}
		} );
		page.on( 'pageerror', ( error ) => {
			if ( ( error.stack ?? '' ).includes( 'performant-activity-log' ) ) {
				errors.push( error.message );
			}
		} );
		for ( const [ tab, path ] of Object.entries( TABS ) ) {
			expect( await openOurs( page, path ), `the ${ tab } tab loads` ).toBe( 200 );
			await expect( page.locator( '#wpbody-content h1' ).first(), `the ${ tab } tab shows our screen` ).toBeVisible();
			expect( page.url(), `the ${ tab } tab stays ours` ).toContain( 'page=perflog' );
		}
		expect( errors, 'console errors from our script' ).toEqual( [] );
		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files, or fatal errors' ).toEqual( [] );
	} );

	test( 'editing a page’s title in the block editor is one edited event with the title diff', async ( { admin, editor, page, requestUtils } ) => {
		test.slow();
		const created = await requestUtils.createPage( { title: 'Conflict old title', content: 'Conflict page.', status: 'publish' } );
		contentEvents( 'reset' );

		await admin.editPost( created.id );
		// A plugin's welcome or feature modal (Yoast shows them to administrators) would cover the title.
		const modal = page.locator( '.components-modal__frame' );
		if ( await modal.first().waitFor( { timeout: 5_000 } ).then( () => true, () => false ) ) {
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toHaveCount( 0 );
		}
		await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).click();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'Conflict new title' );
		// Save with the shortcut: Wordfence's onboarding banner sits over the editor's Save button.
		await page.keyboard.press( 'ControlOrMeta+S' );
		await expect( page.locator( '.components-snackbar', { hasText: 'Page updated.' } ) ).toBeVisible( { timeout: SLOW } );

		const rows = JSON.parse( contentEvents( 'read', created.id ) ) as ContentRow[];
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ created.id }`, params: { force: true } } );
		expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'edited' ] );
		expect( rows[ 0 ].data.diff.post_title ).toEqual( { old: 'Conflict old title', new: 'Conflict new title' } );
	} );

	test.describe( 'logged out', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );

		test( 'five wrong passwords then a good one: one collapsed row and one login', async ( { page } ) => {
			loginEvents( 'reset' );
			for ( let i = 1; i <= 5; i++ ) {
				await failLogin( page, `wrong-${ i }` );
			}
			await page.goto( '/wp-login.php' );
			await page.waitForFunction( () => [ 'user_login', 'user_pass' ].includes( document.activeElement?.id ?? '' ) );
			await page.locator( '#user_login' ).fill( 'login_tester' );
			await page.locator( '#user_pass' ).fill( 'LoginTester2026' );
			await page.locator( '#wp-submit' ).click( { noWaitAfter: true } );
			await expect( page ).not.toHaveURL( /wp-login\.php/, { timeout: SLOW } );

			const rows = JSON.parse( loginEvents( 'read' ) ) as AuthRow[];
			const failed = rows.filter( ( row ) => row.action === 'login_failed' );
			const logins = rows.filter( ( row ) => row.action === 'login' );
			expect( failed ).toHaveLength( 1 );
			expect( failed[ 0 ].count ).toBe( 5 );
			expect( logins ).toHaveLength( 1 );
			expect( logins[ 0 ].object_id ).toBe( failed[ 0 ].object_id );
		} );

		test( 'a front-end page load adds no row', async ( { baseURL } ) => {
			const before = listed().length;
			const visitor = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
			expect( ( await visitor.get( '/' ) ).status(), 'the home page loads' ).toBe( 200 );
			await visitor.dispose();
			expect( listed().length, 'rows after a logged-out front-end load' ).toBe( before );
		} );
	} );

	// #116: Elementor's and LiteSpeed's bookkeeping options, and core's recently_activated, are recorded.
	test.fixme( 'Dashboard, Posts and Plugins, with nothing changed, record no setting event', async ( { admin } ) => {
		test.slow();
		contentEvents( 'reset' );
		for ( const screen of ADMIN_SCREENS ) {
			await admin.page.goto( `/wp-admin/${ screen }`, { timeout: SLOW } );
		}
		const names = listed( '--type=setting' ).map( ( row ) => row.object_id );
		expect( names, 'options recorded as settings while nobody changed one (P3, Must never 5)' ).toEqual( [] );
	} );
} );
