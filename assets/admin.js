// Temporary Login screen. The copy button lives on the one-time result page (an inline script, so the
// link never passes through a file). Revoke all asks first; without JavaScript it submits directly.
document.addEventListener( 'submit', function ( event ) {
	var message = event.target.getAttribute && event.target.getAttribute( 'data-perftl-confirm' );
	if ( message && ! window.confirm( message ) ) {
		event.preventDefault();
	}
} );

// Diagnostics tab: copy the text, then say so for screen readers.
document.addEventListener( 'click', function ( event ) {
	var button = event.target.closest && event.target.closest( '[data-perftl-copy]' );
	var field = button && document.getElementById( button.getAttribute( 'data-perftl-copy' ) );
	if ( ! field ) {
		return;
	}
	field.select();
	if ( ! navigator.clipboard ) {
		return;
	}
	navigator.clipboard.writeText( field.value ).then( function () {
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( button.getAttribute( 'data-perftl-copied' ) );
		}
	} );
} );
