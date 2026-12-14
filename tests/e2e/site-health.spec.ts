import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Copy diagnostics in Tools → Site Health → Info (#48): our section, and core's
// "Copy site info to clipboard" text, which prints each field's key, not its label.
const PLUGIN = 'performant-activity-log/performant-activity-log';

test.describe( 'Site Health → Info', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'shows our section, and the copied site info includes it', async ( { admin, page }, testInfo ) => {
		await admin.visitAdminPage( 'site-health.php', 'tab=debug' );

		const toggle = page.getByRole( 'button', { name: 'Performant Activity Log', exact: true } );
		await expect( toggle ).toBeVisible();
		await toggle.click();
		const panel = page.locator( '#health-check-accordion-block-performant-activity-log' );
		await expect( panel ).toBeVisible();
		await expect( panel.locator( 'tr', { hasText: 'Table' } ).first() ).toContainText( 'exists' );
		await expect( panel ).toContainText( 'Object cache drop-in' );
		await testInfo.attach( 'site-health-info', { body: await page.screenshot( { fullPage: true } ), contentType: 'image/png' } );

		const copied = await page.locator( '.site-health-copy-buttons .copy-button' ).getAttribute( 'data-clipboard-text' );
		expect( copied ).toContain( '### performant-activity-log ###' );
		expect( copied ).toMatch( /\ntable: exists\n/ );
		expect( copied ).toMatch( /\nproblems: none found\n/ );
	} );
} );
