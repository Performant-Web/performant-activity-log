import { randomBytes } from 'node:crypto';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { editorAccount, logEvents, wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// Tools → Activity Log (#5). The events come from tests/e2e/fixtures/log-events.php: 53 content
// edits by admin, one plugin activation by WP-CLI (the oldest, 2026-10-01) and one settings change
// by editor_jo (the newest): 55 in all.
const SCREEN = 'tools.php?page=perflog';
const PLUGIN = 'performant-activity-log/performant-activity-log';
const MISSING = 'The log table is missing. Repair creates it again; your settings are kept.';
const HOUR_IN_SECONDS = 3600;
const LOST =/2 events could not be saved, most recently on .+\. The database said: Unknown column 'no_such_column'/;

test.describe( 'Log screen', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		logEvents( 'seed' );
	} );

	// A failure says which rows the table held, so an extra event names itself (#87).
	test.afterEach( async ( {}, testInfo ) => {
		if ( testInfo.status !== testInfo.expectedStatus ) {
			let rows: string;
			try {
				rows = logEvents( 'dump' );
			} catch ( error ) {
				rows = `No rows: ${ String( error ) }`;
			}
			await testInfo.attach( 'events-table', { body: rows, contentType: 'text/plain' } );
		}
	} );

	// #87: the seed's oldest row (2026-10-01) is past the 60-day retention, and any page load may
	// spawn WP-Cron. A prune that is due when the seed runs must wait, or it deletes rows mid-test.
	test( 'the seed puts off a prune that is due', () => {
		wpCli( 'cron event schedule perflog_prune now' );
		logEvents( 'seed' );
		const wait = Number( wpCli( `eval 'echo wp_next_scheduled( "perflog_prune" ) - time();'` ) );
		expect( wait ).toBeGreaterThan( HOUR_IN_SECONDS );
	} );

	test( 'lists events newest first, 50 a page', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Activity Log' } ) ).toBeVisible();
		const events = page.locator( 'tr.perflog-event' );
		await expect( events ).toHaveCount( 50 );
		await expect( events.nth( 0 ) ).toContainText( 'Changed the site title' );
		await expect( events.nth( 1 ) ).toContainText( 'Updated “Post 53”' );
		await expect( page.locator( '.displaying-num' ) ).toHaveText( '55 events' );
		await expect( events.nth( 0 ).locator( 'time' ) ).toHaveAttribute( 'datetime', '2026-11-20T09:00:00Z' );

		await page.locator( '.perflog-pages' ).getByRole( 'link', { name: '2', exact: true } ).click();
		await expect( events ).toHaveCount( 5 );
		await expect( events.nth( 0 ) ).toContainText( 'Updated “Post 04”' );
		await expect( events.nth( 4 ) ).toContainText( 'Activated Akismet Anti-spam' );
	} );

	test( 'search, each filter and Clear filters', async ( { admin, page } ) => {
		const events = page.locator( 'tr.perflog-event' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'link', { name: 'Clear filters' } ) ).toHaveCount( 0 );

		await page.getByLabel( 'Search the log', { exact: true } ).fill( 'Akismet' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( events ).toHaveCount( 1 );
		await expect( events.nth( 0 ) ).toContainText( 'Activated Akismet Anti-spam' );

		await page.getByRole( 'link', { name: 'Clear filters' } ).click();
		await expect( page.locator( '.displaying-num' ) ).toHaveText( '55 events' );

		await page.getByLabel( 'User', { exact: true } ).selectOption( { label: 'editor_jo' } );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( events ).toHaveCount( 1 );
		await expect( events.nth( 0 ) ).toContainText( 'Changed the site title' );
		await page.getByRole( 'link', { name: 'Clear filters' } ).click();

		await page.getByLabel( 'Type', { exact: true } ).selectOption( 'plugin' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( events ).toHaveCount( 1 );
		await expect( events.nth( 0 ) ).toContainText( 'Activated Akismet Anti-spam' );
		await page.getByRole( 'link', { name: 'Clear filters' } ).click();

		await page.getByLabel( 'From', { exact: true } ).fill( '2026-11-20' );
		await page.getByLabel( 'To', { exact: true } ).fill( '2026-11-30' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( events ).toHaveCount( 1 );
		await expect( events.nth( 0 ) ).toContainText( 'Changed the site title' );

		await page.getByLabel( 'Search the log', { exact: true } ).fill( 'nothing like this' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		await expect( page.getByText( 'No events match these filters.' ) ).toBeVisible();

		await page.getByRole( 'link', { name: 'Clear filters' } ).click();
		await expect( page.locator( '.displaying-num' ) ).toHaveText( '55 events' );
		await expect( page.getByRole( 'link', { name: 'Clear filters' } ) ).toHaveCount( 0 );
	} );

	// F16: choose a Role, then follow a row's Similar events link, by keyboard.
	test( 'Role filter, then Similar events, by keyboard', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'administrator' );
		await page.getByRole( 'button', { name: 'Filter' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( page.getByText( 'Users who have since been deleted or changed role are not matched.' ) ).toBeVisible();
		await expect( page.locator( 'tr.perflog-event' ) ).toHaveCount( 50 );
		await expect( page.getByText( 'Changed the site title' ) ).toHaveCount( 0 );

		await page.getByRole( 'button', { name: /Details/ } ).first().focus();
		await page.keyboard.press( 'Enter' );
		await page.getByRole( 'link', { name: 'Similar events' } ).first().focus();
		await page.keyboard.press( 'Enter' );
		await expect( page ).toHaveURL( /event_action=/ );
		await expect( page.locator( 'tr.perflog-event' ).first() ).toBeVisible();
	} );

	test( 'Who links to the user, details link to the item', async ( { admin, page } ) => {
		const events = page.locator( 'tr.perflog-event' );
		await admin.visitAdminPage( SCREEN );
		await events.nth( 0 ).getByRole( 'link', { name: 'editor_jo' } ).click();
		await expect( events ).toHaveCount( 1 );
		await page.getByRole( 'link', { name: 'Clear filters' } ).click();

		await events.nth( 1 ).getByRole( 'button', { name: /^Details/ } ).click();
		await page.locator( 'tr.perflog-details:visible' ).getByRole( 'link', { name: 'Show everything for this item' } ).click();
		await expect( events ).toHaveCount( 1 );
		await expect( events.nth( 0 ) ).toContainText( 'Updated “Post 53”' );
	} );

	// #54: "Open this item" goes to the object's own screen, here the page's block editor.
	test( 'Open this item opens the edited page in the block editor', async ( { admin, page, requestUtils } ) => {
		const title = `Linked page ${ randomBytes( 4 ).toString( 'hex' ) }`;
		const created = await requestUtils.createPage( { title: 'Draft title', status: 'publish' } );
		try {
			await requestUtils.rest( { method: 'POST', path: `/wp/v2/pages/${ created.id }`, data: { title } } );
			// The event is written at the end of that request, which may be after its response.
			await expect.poll( () => logEvents( 'dump' ) ).toContain( `Edited page “${ title }”` );

			const events = page.locator( 'tr.perflog-event' );
			await admin.visitAdminPage( `${ SCREEN }&s=${ encodeURIComponent( title ) }` );
			await expect( events ).toHaveCount( 1 );
			await events.nth( 0 ).getByRole( 'button', { name: /^Details/ } ).click();
			await page.locator( 'tr.perflog-details:visible' ).getByRole( 'link', { name: 'Open this item' } ).click();

			await expect( page ).toHaveURL( new RegExp( `post\\.php\\?post=${ created.id }&action=edit` ) );
			await expect( page.locator( 'body.block-editor-page' ) ).toBeVisible();
		} finally {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ created.id }`, params: { force: true } } );
		}
	} );

	// #241: at 390 px nothing is past the screen's edge, and a diff shows Before above After.
	test( 'at 390 px the rows stack and the diff fits', async ( { admin, page, requestUtils } ) => {
		const title = `Narrow page ${ randomBytes( 4 ).toString( 'hex' ) }`;
		const created = await requestUtils.createPage( { title: 'Draft title', status: 'publish' } );
		try {
			await requestUtils.rest( { method: 'POST', path: `/wp/v2/pages/${ created.id }`, data: { title } } );
			await expect.poll( () => logEvents( 'dump' ) ).toContain( `Edited page “${ title }”` );

			await page.setViewportSize( { width: 390, height: 844 } );
			await admin.visitAdminPage( `${ SCREEN }&s=${ encodeURIComponent( title ) }` );
			const first = page.locator( 'tr.perflog-event' ).nth( 0 );
			// The stacked filters (Role, IP address) fill the first screen at this width.
			await first.scrollIntoViewIfNeeded();
			await expect( first.locator( 'td.column-type' ) ).toBeInViewport();
			await expect( first.locator( 'td.column-ip' ) ).toBeInViewport();
			// The labels are CSS content (::before), which text matching can't see.
			const label = ( selector: string ) => first.locator( selector ).evaluate( ( el ) => getComputedStyle( el, '::before' ).content );
			expect( await label( 'td.column-type' ) ).toBe( '"Type"' );
			expect( await label( 'td.column-ip' ) ).toBe( '"IP address"' );

			await first.getByRole( 'button', { name: /^Details/ } ).click();
			const details = page.locator( 'tr.perflog-details:visible' );
			// Scrolling down is fine; being past the right edge is not.
			const after = details.locator( 'td.diff-addedline' ).first();
			await after.scrollIntoViewIfNeeded();
			await expect( after ).toBeInViewport();
			const heading = details.locator( 'th', { hasText: 'After' } ).first();
			await heading.scrollIntoViewIfNeeded();
			await expect( heading ).toBeInViewport();
			expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );
		} finally {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ created.id }`, params: { force: true } } );
		}
	} );

	test( 'Tab reaches Details; Enter opens it', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const first = page.locator( 'tr.perflog-event' ).nth( 0 );
		const details = first.getByRole( 'button', { name: /^Details/ } );
		await expect( details ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( page.locator( 'tr.perflog-details' ).nth( 0 ) ).toBeHidden();

		await first.getByRole( 'link', { name: 'editor_jo' } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( details ).toBeFocused();
		await page.keyboard.press( 'Enter' );

		await expect( details ).toHaveAttribute( 'aria-expanded', 'true' );
		const row = page.locator( 'tr.perflog-details' ).nth( 0 );
		await expect( row ).toBeVisible();
		await expect( row ).toContainText( 'Our site' );
		await expect( row ).toContainText( 'Safari on macOS' );
		await expect( row ).toContainText( 'blogname' );

		await page.keyboard.press( 'Enter' );
		await expect( details ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( row ).toBeHidden();
	} );

	test( 'our assets and nothing in the admin bar elsewhere', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( 'link[href*="admin-log.css"], script[src*="admin-log.js"]' ) ).toHaveCount( 0 );
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( 'link[href*="admin-log.css"]' ) ).toHaveCount( 1 );
		await expect( page.locator( '#wpadminbar [id*="perflog"]' ) ).toHaveCount( 0 );
	} );

	test( 'missing table: notice and Repair on this screen only', async ( { admin, page } ) => {
		logEvents( 'drop' );
		for ( const screen of [ 'index.php', 'plugins.php', 'tools.php' ] ) {
			await admin.visitAdminPage( screen );
			await expect( page.getByText( MISSING ) ).toHaveCount( 0 );
		}

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByText( MISSING ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Repair' } ).click();

		await expect( page.getByText( 'The log table is back.' ) ).toBeVisible();
		await expect( page.getByText( MISSING ) ).toHaveCount( 0 );
		await expect( page.getByText( 'Nothing logged yet. Events appear here as people change things on your site.' ) ).toBeVisible();
	} );

	test( 'a failed write: notice on this screen only, until dismissed', async ( { admin, page } ) => {
		logEvents( 'fail' );
		for ( const screen of [ 'index.php', 'plugins.php' ] ) {
			await admin.visitAdminPage( screen );
			await expect( page.getByText( LOST ) ).toHaveCount( 0 );
		}

		await admin.visitAdminPage( SCREEN );
		const notice = page.locator( '.perflog-write-error' );
		await expect( notice ).toContainText( LOST );
		await notice.getByRole( 'button', { name: 'Dismiss' } ).click();

		await expect( page.getByRole( 'heading', { level: 1, name: 'Activity Log' } ) ).toBeVisible();
		await expect( page.getByText( LOST ) ).toHaveCount( 0 );
		await expect( page.locator( '.displaying-num' ) ).toHaveText( '55 events' );
	} );
} );

test.describe( 'Log screen without the capability', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );
	const login = 'perflog_e2e_editor';
	const password = `E2e${ randomBytes( 16 ).toString( 'hex' ) }`;

	test.beforeAll( () => {
		try {
			editorAccount( 'delete', login );
		} catch {
			// Not there: the usual case.
		}
		editorAccount( 'create', login, password );
	} );

	test.afterAll( () => {
		editorAccount( 'delete', login );
	} );

	test( 'an editor has no menu item and is not allowed in', async ( { page } ) => {
		await submitLoginForm( page, login, password );
		await expect( page.locator( '#wpadminbar' ) ).toBeVisible();

		await page.goto( '/wp-admin/tools.php' );
		await expect( page.locator( '#adminmenu a[href="tools.php?page=perflog"]' ) ).toHaveCount( 0 );

		const response = await page.goto( `/wp-admin/${ SCREEN }` );
		expect( response?.status() ).toBe( 403 );
		await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
	} );
} );
