/**
 * Activity Log → Support: the "Copy diagnostics" button. Without JavaScript the button stays
 * hidden and the read-only textarea is there to select by hand. When the clipboard is refused,
 * the text is selected and the message says which keys copy it.
 */
( function () {
	const button = document.querySelector( '.perflog-copy' );
	const field = document.getElementById( 'perflog-diagnostics' );
	const status = document.querySelector( '.perflog-copy-status' );
	if ( ! button || ! field || ! status ) {
		return;
	}

	function say( message ) {
		status.textContent = message;
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( message, 'polite' );
		}
	}

	function fallback() {
		field.focus();
		field.select();
		say( button.dataset.fallback );
	}

	button.hidden = false;
	button.addEventListener( 'click', function () {
		status.textContent = '';
		if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
			fallback();
			return;
		}
		navigator.clipboard.writeText( field.value ).then( function () {
			say( button.dataset.copied );
		}, fallback );
	} );
} )();
