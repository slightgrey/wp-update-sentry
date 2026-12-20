/**
 * Settings → UpdateSentry: copy buttons, confirm destructive actions.
 */
( function () {
	'use strict';

	/**
	 * Copies text to the clipboard, falling back to execCommand on plain-HTTP pages.
	 *
	 * @param {HTMLInputElement} input Field holding the text.
	 * @return {Promise<void>} Resolves once copied.
	 */
	function copyField( input ) {
		if ( window.isSecureContext && navigator.clipboard ) {
			return navigator.clipboard.writeText( input.value );
		}

		input.select();
		document.execCommand( 'copy' );
		return Promise.resolve();
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-updatesentry-copy]' );
		if ( ! button ) {
			return;
		}

		var input = document.getElementById( button.getAttribute( 'data-updatesentry-copy' ) );
		if ( ! input ) {
			return;
		}

		var label = button.querySelector( 'span' ) || button;
		var text = label.textContent;

		copyField( input ).then( function () {
			label.textContent = button.getAttribute( 'data-copied-label' ) || text;
			button.classList.add( 'is-copied' );
			window.setTimeout( function () {
				label.textContent = text;
				button.classList.remove( 'is-copied' );
			}, 2000 );
		} );
	} );

	document.addEventListener( 'submit', function ( event ) {
		var message = event.target.getAttribute( 'data-updatesentry-confirm' );
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );
} )();
