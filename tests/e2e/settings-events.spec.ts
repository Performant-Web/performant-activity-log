import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { settingsEvents } from './utils/debug-log';

// Settings events (#15): changing the site title on Settings → General is one `setting` event with
// the old and new title (SPEC §6 F1). The rows are read with WP-CLI (tests/e2e/fixtures/settings-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type SettingRow = {
	action: string;
	summary: string;
	user_label: string;
	data: { old: string; new: string };
};

test.describe( 'Settings events', () => {
	let original = '';

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		original = settingsEvents( 'reset', 'Old site title' ).trim();
	} );

	test.afterEach( () => {
		settingsEvents( 'reset', original );
	} );

	test( 'changing the site title on Settings → General is one event with both titles', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'options-general.php' );
		await page.getByRole( 'textbox', { name: 'Site Title' } ).fill( 'New site title' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		const rows = JSON.parse( settingsEvents( 'read' ) ) as SettingRow[];
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].action ).toBe( 'updated' );
		expect( rows[ 0 ].summary ).toBe( 'Changed setting blogname' );
		expect( rows[ 0 ].data ).toEqual( { old: 'Old site title', new: 'New site title' } );
		expect( rows[ 0 ].user_label ).not.toBe( 'WP-CLI' );
	} );
} );
