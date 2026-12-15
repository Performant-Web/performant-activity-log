import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, prune, readDebugLog, resetSettings, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §10, #38): activate → every screen of ours →
// the main flow → deactivate → uninstall, with nothing of ours in debug.log and, after uninstall,
// nothing with our prefix left (tests/e2e/fixtures/leftovers.php), or, with "Keep the activity log
// when the plugin is deleted" ticked, only what it keeps. Uninstall runs uninstall.php through
// WP-CLI with --skip-delete: the plugin's folder is this checkout, which deleting would remove.
const SCREENS = [ OUR_SCREEN, `${ OUR_SCREEN }&tab=settings`, `${ OUR_SCREEN }&tab=support` ];
const KEPT = [ 'perflog_db_version', 'perflog_events', 'perflog_settings' ];

function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-activity-log/tests/e2e/fixtures/leftovers.php' ) );
}

/** A leftover's name without where it was found or the table prefix. */
function name( leftover: string ): string {
	const bare = leftover.replace( /^[a-z_]+:/, '' );
	return bare.endsWith( 'perflog_events' ) ? 'perflog_events' : bare;
}

test.describe.serial( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		resetSettings();
		testsCli( 'wp site option delete perflog_settings >/dev/null 2>&1 || true' );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	for ( const keep of [ false, true ] ) {
		test( `activate, use, deactivate and uninstall ${ keep ? 'keeping the log' : 'leaves nothing behind' }`, async ( { browser, page, admin, editor, requestUtils } ) => {
			await setPluginStatus( requestUtils, 'active' );
			clearDebugLog();

			for ( const screen of SCREENS ) {
				const response = await page.goto( screen );
				expect( response?.status(), `${ screen } loads` ).toBe( 200 );
			}
			await mainFlow( { browser, page, admin, editor, requestUtils } );
			prune( 'run' );
			if ( keep ) {
				await page.goto( `${ OUR_SCREEN }&tab=settings` );
				await page.getByRole( 'checkbox', { name: 'Keep the activity log when the plugin is deleted' } ).check();
				await page.getByRole( 'button', { name: 'Save Changes' } ).click();
				await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
			}

			await setPluginStatus( requestUtils, 'inactive' );
			expect( wpCli( 'plugin uninstall performant-activity-log --skip-delete' ) ).toContain( 'Success' );

			expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
			const found = leftovers();
			console.log( `Leftovers (${ keep ? 'kept' : 'removed' }):`, found );
			if ( keep ) {
				expect( found.map( name ).sort(), 'only what "keep" keeps' ).toEqual( KEPT );
			} else {
				expect( found, 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
			}
		} );
	}
} );
