/**
 * Activity Log screen: each event's "Details" button opens and closes its details row.
 * A native button, so Enter and Space work without extra key handling.
 */
( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.perflog-toggle' );
		if ( ! button ) {
			return;
		}
		var row = document.getElementById( button.getAttribute( 'aria-controls' ) );
		if ( ! row ) {
			return;
		}
		var open = 'true' !== button.getAttribute( 'aria-expanded' );
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		row.hidden = ! open;
	} );
}() );
