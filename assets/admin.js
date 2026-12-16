/* UAE E-Invoicing by EmiraIT: the buttons on the settings page and on the order screen. No dependencies. */
( function () {
	'use strict';
	var cfg = window.emiraitEinvoice || {};

	function post( data ) {
		var body = new URLSearchParams();
		Object.keys( data ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	function show( box, res ) {
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! res || ( ! res.message && res.ok ) ) {
			return;
		}
		var p = document.createElement( 'div' );
		p.className = 'notice inline ' + ( res.ok ? 'notice-success' : 'notice-error' );
		var text = document.createElement( 'p' );
		text.style.whiteSpace = 'pre-line';
		text.textContent = res.message || cfg.failed;
		p.appendChild( text );
		if ( res.get_key ) {
			var a = document.createElement( 'a' );
			a.href = cfg.keyUrl;
			a.target = '_blank';
			a.rel = 'noopener';
			a.className = 'button';
			a.textContent = cfg.getKey;
			var q = document.createElement( 'p' );
			q.appendChild( a );
			p.appendChild( q );
		}
		box.appendChild( p );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.emirait-settings-action, .emirait-order-action' );
		if ( ! btn || btn.disabled ) {
			return;
		}
		e.preventDefault();
		var settings = btn.classList.contains( 'emirait-settings-action' );
		var scope = btn.closest( settings ? 'td' : '.emirait-box' );
		var result = scope && scope.querySelector( '.emirait-result' );
		var data;
		var popup = null;

		if ( settings ) {
			data = { action: btn.dataset.action, _ajax_nonce: btn.dataset.nonce };
		} else {
			var doc = btn.closest( '.emirait-doc' );
			data = { action: 'emirait_einvoice_order', _ajax_nonce: scope.dataset.nonce, id: doc.dataset.id, do: btn.dataset.do };
			// Opened now, while the click still counts, so the browser does not block it as a pop-up.
			if ( btn.dataset.do === 'pdf' || btn.dataset.do === 'compliance' ) {
				popup = window.open( '', '_blank' );
			}
		}

		var label = btn.textContent;
		btn.disabled = true;
		btn.textContent = cfg.working;
		post( data )
			.then( function ( res ) {
				if ( popup ) {
					if ( res.ok && res.url ) {
						popup.opener = null;
						popup.location = res.url;
						return;
					}
					popup.close();
				}
				if ( res.reload ) {
					window.location.reload();
					return;
				}
				show( result, res );
			} )
			.catch( function () {
				if ( popup ) {
					popup.close();
				}
				show( result, { ok: false, message: cfg.failed } );
			} )
			.finally( function () {
				btn.disabled = false;
				btn.textContent = label;
			} );
	} );

	// The credit note reason is saved as soon as it is chosen.
	document.addEventListener( 'change', function ( e ) {
		var select = e.target.closest( '.emirait-reason-select' );
		if ( ! select ) {
			return;
		}
		var box = select.closest( '.emirait-box' );
		post( {
			action: 'emirait_einvoice_order',
			_ajax_nonce: box.dataset.nonce,
			id: select.closest( '.emirait-doc' ).dataset.id,
			do: 'reason',
			reason: select.value,
		} ).catch( function () {
			show( box.querySelector( '.emirait-result' ), { ok: false, message: cfg.failed } );
		} );
	} );
} )();
