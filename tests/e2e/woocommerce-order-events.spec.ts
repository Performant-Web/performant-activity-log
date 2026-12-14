import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wooOrderEvents } from './utils/debug-log';

// WooCommerce order events (#26): changing an order's status from Processing to Completed in the
// admin is one `woocommerce` / `status_changed` event with both statuses (SPEC §6 F1), on whichever
// order storage the site uses. Runs on a site with WooCommerce (bin/dev up with WOOCOMMERCE=on);
// skips without it. The rows are read with WP-CLI (tests/e2e/fixtures/woocommerce-order-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type OrderRow = {
	action: string;
	summary: string;
	data: Record< string, unknown >;
};

test.describe( 'WooCommerce order events', () => {
	let orderId = 0;
	let editUrl = '';

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const setup = JSON.parse( wooOrderEvents( 'setup' ) ) as { woocommerce: boolean; id?: number; edit?: string };
		test.skip( ! setup.woocommerce, 'WooCommerce is not active on this site.' );
		orderId = setup.id ?? 0;
		editUrl = setup.edit ?? '';
	} );

	test.afterEach( () => {
		if ( orderId ) {
			wooOrderEvents( 'cleanup', orderId );
		}
	} );

	test( 'completing a processing order in the admin is one status_changed event with both statuses', async ( { page } ) => {
		await page.goto( editUrl );
		// The status select is enhanced (selectWoo): set the underlying select, as choosing in the list does.
		await page.locator( '#order_status' ).evaluate( ( select: HTMLSelectElement ) => {
			select.value = 'wc-completed';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		await page.locator( 'button.save_order' ).click();
		await expect( page.getByText( 'Order updated.' ) ).toBeVisible();

		const rows = JSON.parse( wooOrderEvents( 'read', orderId ) ) as OrderRow[];
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].action ).toBe( 'status_changed' );
		expect( rows[ 0 ].summary ).toBe( `Order #${ orderId } status changed from Processing to Completed` );
		expect( rows[ 0 ].data ).toEqual( { order_number: String( orderId ), from: 'processing', to: 'completed' } );
	} );
} );
