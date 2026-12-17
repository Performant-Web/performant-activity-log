import { readFileSync } from 'node:fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { logEvents } from './utils/debug-log';

// Export CSV and Export JSON on Tools → Activity Log (#194, F7). The events come from
// tests/e2e/fixtures/log-events.php; its content edits fill more than one page, so the export
// shows it covers the whole view, not only the page on screen.
const SCREEN = 'tools.php?page=perflog';
const PLUGIN = 'performant-activity-log/performant-activity-log';
const BOM = '﻿';

/** Click an export button and return the downloaded file's name and text. */
async function download( page: Page, name: string ): Promise<{ file: string; text: string }> {
	const [ file ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'link', { name, exact: true } ).click() ] );
	return { file: file.suggestedFilename(), text: readFileSync( String( await file.path() ), 'utf8' ) };
}

test.describe( 'Export', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		logEvents( 'seed' );
	} );

	test( 'exports every event the filtered view shows, as CSV and JSON', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Type', { exact: true } ).selectOption( 'content' );
		await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
		const shown = Number( ( await page.locator( '.displaying-num' ).innerText() ).replace( /\D/g, '' ) );
		expect( shown ).toBeGreaterThan( 50 );

		const csv = await download( page, 'Export CSV' );
		expect( csv.file ).toMatch( /^activity-log-.+-\d{14}\.csv$/ );
		expect( csv.text.startsWith( BOM ) ).toBe( true );
		const lines = csv.text.slice( BOM.length ).trim().split( '\n' );
		const header = lines[ 0 ].split( ',' );
		const typeColumn = header.indexOf( 'type' );
		expect( typeColumn ).toBeGreaterThan( -1 );
		// The fixture's summaries and data hold no line breaks, so one line is one event.
		expect( lines.length - 1 ).toBe( shown );
		// id, ts, user_id and user come before type and hold no comma in the fixture.
		expect( lines.slice( 1 ).filter( ( line ) => line.split( ',' )[ typeColumn ] !== 'content' ) ).toEqual( [] );

		const json = await download( page, 'Export JSON' );
		expect( json.file ).toMatch( /^activity-log-.+-\d{14}\.json$/ );
		const items = JSON.parse( json.text ) as Array<{ type: string }>;
		expect( items ).toHaveLength( shown );
		expect( new Set( items.map( ( item ) => item.type ) ) ).toEqual( new Set( [ 'content' ] ) );
	} );

	test( 'no buttons when the view has no events', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ SCREEN }&s=no-event-says-this` );
		await expect( page.locator( 'tr.perflog-event' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: 'Export CSV' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: 'Export JSON' } ) ).toHaveCount( 0 );
	} );
} );
