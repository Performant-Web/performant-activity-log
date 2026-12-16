import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, wooHpos } from './utils/debug-log';

// WooCommerce HPOS and block-checkout compatibility (#62, #120, STANDARDS §7.3): with WooCommerce's order
// tables on, WooCommerce lists the plugin as compatible with both, and neither its Features screen nor the
// Plugins screen warns about it. Runs on a site with WooCommerce (bin/dev up with WOOCOMMERCE=on);
// skips without it. HPOS is turned on and back with WP-CLI (tests/e2e/fixtures/woocommerce-hpos.php).
const PLUGIN_FILE = 'performant-activity-log/performant-activity-log.php';

type Compatible = { compatible: string[]; incompatible: string[]; uncertain: string[] };

test.describe( 'WooCommerce HPOS compatibility', () => {
	let before: 'yes' | 'no' | '' = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: '/wp/v2/plugins/performant-activity-log/performant-activity-log', data: { status: 'active' } } );
	} );

	test.beforeEach( () => {
		const setup = JSON.parse( wooHpos( 'setup' ) ) as { woocommerce: boolean; before?: 'yes' | 'no' };
		test.skip( ! setup.woocommerce, 'WooCommerce is not active on this site.' );
		before = setup.before ?? 'no';
		clearDebugLog();
	} );

	test.afterEach( () => {
		if ( before ) {
			wooHpos( 'cleanup', before );
		}
	} );

	test( 'WooCommerce lists the plugin as compatible with its order tables', () => {
		const plugins = JSON.parse( wooHpos( 'compatible' ) ) as Compatible;
		expect( plugins.compatible ).toContain( PLUGIN_FILE );
		expect( plugins.incompatible ).not.toContain( PLUGIN_FILE );
		expect( plugins.uncertain ).not.toContain( PLUGIN_FILE );
	} );

	test( 'WooCommerce lists the plugin as compatible with the cart and checkout blocks', () => {
		const plugins = JSON.parse( wooHpos( 'compatible', 'cart_checkout_blocks' ) ) as Compatible;
		expect( plugins.compatible ).toContain( PLUGIN_FILE );
		expect( plugins.incompatible ).not.toContain( PLUGIN_FILE );
		expect( plugins.uncertain ).not.toContain( PLUGIN_FILE );
	} );

	test( 'the Features and Plugins screens do not warn about the plugin', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=wc-settings&tab=advanced&section=features' );
		await expect( page.locator( '#mainform' ) ).toBeVisible();
		await expect( page.locator( '#wpbody-content' ) ).not.toContainText( /incompatible[^]*Performant Activity Log/i );

		await admin.visitAdminPage( 'plugins.php' );
		const row = page.locator( `tr[data-plugin="${ PLUGIN_FILE }"]` );
		await expect( row.first() ).toBeVisible();
		// WooCommerce puts its warning in the plugin's row, or in a row of its own right after it.
		const rows = page.locator( `tr[data-plugin="${ PLUGIN_FILE }"], tr[data-plugin="${ PLUGIN_FILE }"] + tr` );
		expect( ( await rows.allInnerTexts() ).join( '\n' ) ).not.toMatch( /incompatible/i );

		const log = readDebugLog().split( '\n' ).filter( ( line ) => /FeaturesController|declare_compatibility|_doing_it_wrong/.test( line ) );
		expect( log ).toEqual( [] );
	} );
} );
