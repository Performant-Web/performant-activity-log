import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { taxonomyEvents } from './utils/debug-log';

// Taxonomy events (#255): renaming a category in Posts → Categories is one `taxonomy` event, and its
// Details in Tools → Activity Log show the name diff.
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Taxonomy events', () => {
	let termId: string;

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		termId = taxonomyEvents( 'setup' ).trim();
	} );

	test.afterEach( () => {
		taxonomyEvents( 'cleanup' );
	} );

	test( 'renaming a category shows its event and the name diff', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'term.php', `taxonomy=category&tag_ID=${ termId }&post_type=post` );
		await page.locator( '#name' ).fill( 'After rename' );
		await page.getByRole( 'button', { name: 'Update' } ).click();
		await expect( page.locator( '#message' ) ).toBeVisible();

		await admin.visitAdminPage( 'tools.php', 'page=perflog' );
		const row = page.locator( 'tr', { hasText: 'Edited category “After rename”' } );
		await expect( row ).toBeVisible();
		await expect( row ).toContainText( 'taxonomy' );
		await row.getByRole( 'button', { name: /details/i } ).click();
		await expect( page.getByText( 'Before rename' ).first() ).toBeVisible();
		await expect( page.getByText( 'After rename' ).first() ).toBeVisible();
	} );
} );
