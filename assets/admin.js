// Temporary Login screen. The copy button lives on the one-time result page (an inline script, so the
// link never passes through a file). Revoke all asks first; without JavaScript it submits directly.
document.addEventListener( 'submit', function ( event ) {
	var message = event.target.getAttribute && event.target.getAttribute( 'data-perftl-confirm' );
	if ( message && ! window.confirm( message ) ) {
		event.preventDefault();
	}
} );
