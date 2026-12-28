import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { resetSettings, testsCli } from './utils/debug-log';

// Every figure on the Statistics tab and the Dashboard widget against the table (QUALITY §9, #316).
// tests/e2e/fixtures/stats-events.php seeds known events and works out the truth by its own SQL.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const FIXTURE = 'wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/stats-events.php';
const SETTINGS = 'tools.php?page=perflog&tab=settings';
const SWITCH = 'Show recent activity on the Dashboard';

type Window = {
	days: string[];
	per_day: Record< string, Record< string, number > >;
	per_type: Record< string, number >;
	users: [ string, number ][];
	failed: Record< string, number >;
};
type Truth = { '7': Window; '30': Window; widget: string[] };

let truth: Truth;

const num = ( text: string ): number => Number( text.replace( /[,.\s]/g, '' ) );

/** "2026-12-28" as the default date format shows it: "December 28, 2026". */
const shown = ( iso: string ): string =>
	new Date( `${ iso }T12:00:00Z` ).toLocaleDateString( 'en-US', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' } );

/** The rows of the table with this caption: every cell's text, row header first. */
async function rows( page: Page, caption: string ): Promise< { head: string[]; body: string[][] } > {
	const table = page.getByRole( 'table', { name: caption } );
	await expect( table ).toBeVisible();
	const head = await table.locator( 'thead th' ).allInnerTexts();
	const body = await table.locator( 'tbody tr' ).evaluateAll( ( trs ) =>
		trs.map( ( tr ) => Array.from( tr.querySelectorAll( 'th, td' ) ).map( ( cell ) => ( cell.textContent ?? '' ).trim() ) )
	);
	return { head, body };
}

test.describe( 'Figures against the table', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test.afterAll( () => {
		resetSettings();
		testsCli( `${ FIXTURE } drop` );
	} );

	test( 'the widget, switched on, lists the 5 newest events in order', async ( { admin, page } ) => {
		await admin.visitAdminPage( SETTINGS );
		await page.getByLabel( SWITCH ).check();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );

		// Seeded after the save, so the save's own event is not in the table.
		testsCli( `${ FIXTURE } seed` );
		truth = JSON.parse( testsCli( `${ FIXTURE } truth` ).trim().split( '\n' ).pop() as string );

		await admin.visitAdminPage( 'index.php' );
		const items = page.locator( '#perflog_recent_activity li' );
		await expect( items ).toHaveCount( 5 );
		const texts = await items.allInnerTexts();
		expect( truth.widget ).toHaveLength( 5 );
		texts.forEach( ( text, i ) => expect( text.trim().endsWith( `, ${ truth.widget[ i ] }` ) ).toBe( true ) );
	} );

	for ( const days of [ 7, 30 ] as const ) {
		test( `Statistics, last ${ days } days: every cell equals the table`, async ( { admin, page } ) => {
			const want = truth[ String( days ) as '7' | '30' ];
			await admin.visitAdminPage( `tools.php?page=perflog&tab=stats&days=${ days }` );

			// Events per day, by type: one column per type, then the total.
			const perDay = await rows( page, 'Events per day, by type' );
			const types = perDay.head.slice( 1, -1 );
			expect( [ ...types ].sort() ).toEqual( Object.keys( want.per_type ).sort() );
			expect( perDay.body ).toHaveLength( want.days.length );
			perDay.body.forEach( ( cells, i ) => {
				const date = want.days[ i ];
				expect( cells[ 0 ] ).toBe( shown( date ) );
				types.forEach( ( type, t ) => expect( num( cells[ t + 1 ] ), `${ date } ${ type }` ).toBe( want.per_day[ date ][ type ] ?? 0 ) );
				const total = Object.values( want.per_day[ date ] ).reduce( ( a, b ) => a + b, 0 );
				expect( num( cells[ cells.length - 1 ] ), `${ date } total` ).toBe( total );
			} );

			// Events by type.
			const byType = await rows( page, 'Events by type' );
			const shownTypes = Object.fromEntries( byType.body.map( ( [ type, n ] ) => [ type, num( n ) ] ) );
			expect( shownTypes ).toEqual( want.per_type );

			// Failed logins per day (the collapsed rows count their data.count).
			const failed = await rows( page, 'Failed logins per day' );
			expect( failed.body ).toHaveLength( want.days.length );
			failed.body.forEach( ( [ date, n ], i ) => {
				expect( date ).toBe( shown( want.days[ i ] ) );
				expect( num( n ), want.days[ i ] ).toBe( want.failed[ want.days[ i ] ] );
			} );

			// The 10 most active users, in order; user 0 is left out.
			const users = await rows( page, 'The 10 most active users' );
			expect( users.body.map( ( [ label, n ] ) => [ label, num( n ) ] ) ).toEqual( want.users );
		} );
	}
} );
