/* LinkVigil Link Health Monitor: scan button and progress. */
( function () {
	'use strict';
	var data = window.BLCB_DATA;
	if ( ! data ) {
		return;
	}
	var button = document.getElementById( 'blcb-scan' );
	var box = document.getElementById( 'blcb-progress' );
	var bar = box ? box.querySelector( '.blcb-progress__bar' ) : null;
	var track = box ? box.querySelector( '.blcb-progress__track' ) : null;
	var text = box ? box.querySelector( '.blcb-progress__text' ) : null;
	var failures = 0;

	function show( percent, message ) {
		if ( ! box ) {
			return;
		}
		box.hidden = false;
		bar.style.width = Math.max( 2, Math.min( 100, percent ) ) + '%';
		track.setAttribute( 'aria-valuenow', String( percent ) );
		text.textContent = message;
	}

	function request( action ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( '_ajax_nonce', data.nonce );
		return fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	function step() {
		request( 'blcb_step' ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				throw new Error( 'step' );
			}
			failures = 0;
			show( res.data.percent, res.data.message );
			if ( res.data.running ) {
				window.setTimeout( step, res.data.busy ? 1500 : 250 );
			} else {
				window.location.reload();
			}
		} ).catch( function () {
			failures++;
			if ( failures > 5 ) {
				show( 0, data.i18n.error );
				if ( button ) {
					button.disabled = false;
				}
				return;
			}
			window.setTimeout( step, 3000 );
		} );
	}

	if ( button ) {
		button.addEventListener( 'click', function () {
			button.disabled = true;
			show( 1, data.i18n.starting );
			request( 'blcb_start' ).then( function ( res ) {
				if ( res && res.success ) {
					show( res.data.percent, res.data.message );
				}
				step();
			} ).catch( step );
		} );
	}

	document.querySelectorAll( '.blcb-confirm' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( e ) {
			if ( ! window.confirm( data.i18n.unlink ) ) {
				e.preventDefault();
			}
		} );
	} );

	document.querySelectorAll( '.blcb-replace-toggle' ).forEach( function ( toggle ) {
		toggle.addEventListener( 'click', function () {
			var form = document.getElementById( toggle.getAttribute( 'aria-controls' ) );
			if ( ! form ) {
				return;
			}
			form.hidden = ! form.hidden;
			toggle.setAttribute( 'aria-expanded', form.hidden ? 'false' : 'true' );
			if ( ! form.hidden ) {
				form.querySelector( 'input[type=url]' ).focus();
			}
		} );
	} );

	if ( data.running ) {
		if ( button ) {
			button.disabled = true;
		}
		show( data.progress.percent, data.progress.message );
		step();
	}
}() );
