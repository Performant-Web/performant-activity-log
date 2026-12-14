/**
 * Activity Log screen: each event's "Details" button opens and closes its details row.
 * A native button, so Enter and Space work without extra key handling.
 */
( function () {
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '.perflog-toggle' );
		if ( ! button ) {
			return;
		}
		const row = document.getElementById(
			button.getAttribute( 'aria-controls' )
		);
		if ( ! row ) {
			return;
		}
		const open = 'true' !== button.getAttribute( 'aria-expanded' );
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		row.hidden = ! open;
	} );
} )();
