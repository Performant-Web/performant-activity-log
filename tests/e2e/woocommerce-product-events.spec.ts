import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wooProductEvents } from './utils/debug-log';

// WooCommerce product events (#25): changing a product's regular price in the product editor is one
// `woocommerce` / `edited` event with the old and new price (SPEC §6 F1). Runs on a site with
// WooCommerce (bin/dev up with WOOCOMMERCE=on); skips without it. The rows are read with WP-CLI
// (tests/e2e/fixtures/woocommerce-product-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type ProductRow = {
	action: string;
	summary: string;
	data: { product_type: string; changed: string[]; diff: Record< string, { old: string; new: string } > };
};

test.describe( 'WooCommerce product events', () => {
	let productId = 0;

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const setup = JSON.parse( wooProductEvents( 'setup' ) ) as { woocommerce: boolean; id?: number };
		test.skip( ! setup.woocommerce, 'WooCommerce is not active on this site.' );
		productId = setup.id ?? 0;
	} );

	test.afterEach( () => {
		if ( productId ) {
			wooProductEvents( 'cleanup', productId );
		}
	} );

	test( 'changing the regular price in the product editor is one edited event with both prices', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'post.php', `post=${ productId }&action=edit` );
		await page.locator( '#_regular_price' ).fill( '14' );
		await page.locator( '#publish' ).click();
		await expect( page.locator( '#message.updated' ) ).toContainText( 'Product updated.' );

		const rows = JSON.parse( wooProductEvents( 'read', productId ) ) as ProductRow[];
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].action ).toBe( 'edited' );
		expect( rows[ 0 ].summary ).toBe( 'Edited product “E2E price product”' );
		expect( rows[ 0 ].data.product_type ).toBe( 'simple' );
		expect( rows[ 0 ].data.changed ).toEqual( [ 'regular_price' ] );
		expect( rows[ 0 ].data.diff.regular_price ).toEqual( { old: '10', new: '14' } );
	} );
} );
