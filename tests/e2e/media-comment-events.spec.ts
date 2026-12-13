import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mediaCommentEvents } from './utils/debug-log';

// Media and comment events (#17): approving a pending comment from Comments and deleting an image
// from Media → Library are one `approved` comment event and one `deleted` media event. The fixtures
// are made and the rows read with WP-CLI (tests/e2e/fixtures/media-comment-events.php).
const PLUGIN = 'performant-activity-log/performant-activity-log';

type Row = { type: string; action: string; object_type: string; object_id: string };

test.describe( 'Media and comment events', () => {
	let ids: { comment: number; attachment: number };

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		ids = JSON.parse( mediaCommentEvents( 'setup' ) );
	} );

	test.afterEach( () => {
		mediaCommentEvents( 'cleanup' );
	} );

	test( 'approving a comment and deleting an image are one event each', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'edit-comments.php', 'comment_status=moderated' );
		const comment = page.locator( `#comment-${ ids.comment }` );
		await comment.hover();
		// Approve is an admin-ajax request; the row's look after it depends on the view, the response doesn't.
		const approved = page.waitForResponse( ( response ) => response.url().includes( 'admin-ajax.php' ) && ( response.request().postData() ?? '' ).includes( 'action=dim-comment' ) );
		await comment.locator( '.approve a' ).click();
		expect( ( await approved ).ok() ).toBe( true );

		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const image = page.locator( `#post-${ ids.attachment }` );
		await image.hover();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await image.locator( 'a.submitdelete' ).click();
		await expect( page.locator( `#post-${ ids.attachment }` ) ).toHaveCount( 0 );

		const rows = JSON.parse( mediaCommentEvents( 'read' ) ) as Row[];
		expect( rows ).toEqual( [
			{ type: 'media', action: 'deleted', object_type: 'attachment', object_id: String( ids.attachment ) },
			{ type: 'comment', action: 'approved', object_type: 'comment', object_id: String( ids.comment ) },
		] );
	} );
} );
