import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wooSettingsEvents } from './utils/debug-log';

// WooCommerce settings events (#27): changing the store's currency on WooCommerce → Settings → General
// is one `woocommerce` / `settings_changed` event with both currencies and the tab (SPEC §6 F1). Runs
// on a site with WooCommerce (bin/dev up with WOOCOMMERCE=on); skips without it. The rows are read
// with WP-CLI (tests/e2e/fixtures/woocommerce-settings-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type SettingRow = {
	action: string;
	summary: string;
	data: { old: string; new: string; tab: string };
};

test.describe( 'WooCommerce settings events', () => {
	let original = '';

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const setup = JSON.parse( wooSettingsEvents( 'setup' ) ) as { woocommerce: boolean; currency?: string };
		test.skip( ! setup.woocommerce, 'WooCommerce is not active on this site.' );
		original = setup.currency ?? 'USD';
	} );

	test.afterEach( () => {
		if ( original ) {
			wooSettingsEvents( 'cleanup', original );
		}
	} );

	test( 'changing the currency on the General tab is one event with both currencies', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=wc-settings&tab=general' );
		// The select is enhanced by selectWoo, which keeps the real one hidden but in the form.
		await page.locator( 'select#woocommerce_currency' ).selectOption( 'EUR', { force: true } );
		await page.locator( 'button[name="save"]' ).click();
		await expect( page.getByText( 'Your settings have been saved.' ) ).toBeVisible();

		const rows = JSON.parse( wooSettingsEvents( 'read' ) ) as SettingRow[];
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].action ).toBe( 'settings_changed' );
		expect( rows[ 0 ].summary ).toBe( 'Changed WooCommerce setting woocommerce_currency' );
		expect( rows[ 0 ].data ).toEqual( { old: 'GBP', new: 'EUR', tab: 'general' } );
	} );
} );
