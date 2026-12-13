import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { contentEvents } from './utils/debug-log';

// Content events (#13): editing a page in the block editor is one `edited` event with the old and
// new title and text in its diff (SPEC §9). The rows are read with WP-CLI (tests/e2e/fixtures/content-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type ContentRow = {
	action: string;
	summary: string;
	data: { post_type: string; changed: string[]; diff: Record< string, { old: string; new: string } > };
};

test.describe( 'Content events', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPages();
	} );

	test( 'editing a page’s title and text is one edited event with the diff', async ( { admin, editor, page, requestUtils } ) => {
		const created = await requestUtils.createPage( {
			title: 'Old page title',
			content: '<!-- wp:paragraph -->\n<p>Old page text</p>\n<!-- /wp:paragraph -->',
			status: 'publish',
		} );
		contentEvents( 'reset' );

		await admin.editPost( created.id );
		const title = editor.canvas.getByRole( 'textbox', { name: 'Add title' } );
		await title.click();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'New page title' );
		await editor.canvas.getByRole( 'document', { name: 'Block: Paragraph' } ).click();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'New page text' );

		await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
		await expect( page.locator( '.components-snackbar', { hasText: 'Page updated.' } ) ).toBeVisible();

		const rows = JSON.parse( contentEvents( 'read', created.id ) ) as ContentRow[];
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].action ).toBe( 'edited' );
		expect( rows[ 0 ].summary ).toBe( 'Edited page “New page title”' );
		expect( rows[ 0 ].data.post_type ).toBe( 'page' );
		expect( rows[ 0 ].data.diff.post_title ).toEqual( { old: 'Old page title', new: 'New page title' } );
		expect( rows[ 0 ].data.diff.post_content.old ).toContain( 'Old page text' );
		expect( rows[ 0 ].data.diff.post_content.new ).toContain( 'New page text' );
	} );
} );
