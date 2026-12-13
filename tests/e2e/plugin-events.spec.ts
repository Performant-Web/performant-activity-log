import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { pluginEvents } from './utils/debug-log';

// Plugin events (#14): activating and then deactivating a plugin from Plugins is two events, newest
// first, with the plugin's name and version (SPEC §6 F1). The rows are read with WP-CLI
// (tests/e2e/fixtures/plugin-events.php). Hello Dolly ships with WordPress.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const FILE = 'hello.php';
const NAVIGATION = 30_000;

type PluginRow = {
	action: string;
	summary: string;
	data: { name: string; version: string };
};

test.describe( 'Plugin events', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		pluginEvents( 'reset', FILE );
	} );

	test.afterEach( () => {
		pluginEvents( 'reset', FILE );
	} );

	test( 'activating and deactivating a plugin from Plugins records both, newest first', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'plugins.php' );
		// Each click is a redirect and a Plugins screen that may check WordPress.org for updates: allow time.
		for ( const [ click, then ] of [ [ 'Activate', 'Deactivate' ], [ 'Deactivate', 'Activate' ] ] ) {
			await page.getByRole( 'link', { name: `${ click } Hello Dolly`, exact: true } ).click( { timeout: NAVIGATION } );
			await expect( page.getByRole( 'link', { name: `${ then } Hello Dolly`, exact: true } ) ).toBeVisible( { timeout: NAVIGATION } );
		}

		const rows = JSON.parse( pluginEvents( 'read', FILE ) ) as PluginRow[];
		expect( rows.map( ( row ) => [ row.action, row.summary ] ) ).toEqual( [
			[ 'deactivated', 'Deactivated plugin Hello Dolly' ],
			[ 'activated', 'Activated plugin Hello Dolly' ],
		] );
		expect( rows[ 0 ].data.name ).toBe( 'Hello Dolly' );
		expect( rows[ 0 ].data.version ).not.toBe( '' );
	} );
} );
