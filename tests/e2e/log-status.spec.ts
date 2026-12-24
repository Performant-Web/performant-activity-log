import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { logEvents, prune } from './utils/debug-log';

// The prune's status line on Tools → Activity Log (#32, SPEC §6 F3): the count, then "not pruned yet" before the
// first run, then the counts the run stored, after running the event with WP-CLI.
const SCREEN = 'tools.php?page=perflog';
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Prune status line', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		logEvents( 'seed' );
		prune( 'forget' );
	} );

	test.afterEach( () => {
		prune( 'forget' );
		logEvents( 'seed' );
	} );

	test( 'says "not pruned yet" before the first run, and the numbers after', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const status = page.locator( '.perflog-prune-status' );
		await expect( status ).toHaveText( /^[\d,]+ events?(, oldest .+)?, not pruned yet$/ );

		prune( 'run' );
		await page.reload();
		await expect( status ).toHaveText( /^[\d,]+ events?(, oldest \d{1,2} \w+ \d{4})?, last pruned .+ ago \(deleted [\d,]+\)$/ );
	} );
} );
