/**
 * Admin glue for the settings screens.
 * Nothing here runs on its own — every request follows a click.
 */
( () => {
	'use strict';

	const cfg = window.catcodeCzPayAdmin;
	if ( ! cfg ) {
		return;
	}

	const post = ( action, body ) => {
		const params = new URLSearchParams( Object.assign( { action: 'catcode_czpay_' + action, nonce: cfg.nonce }, body || {} ) );
		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: params,
		} ).then( ( r ) => r.json() );
	};

	const say = ( selector, text, ok ) => {
		const node = document.querySelector( selector );
		if ( ! node ) {
			return;
		}
		node.textContent = text;
		node.className = 'description ' + ( ok ? 'ccczpay-ok' : 'ccczpay-err' );
	};

	const busy = ( btn, on ) => {
		if ( ! btn ) {
			return;
		}
		btn.disabled = on;
		btn.classList.toggle( 'disabled', on );
	};

	const value = ( id ) => {
		const field = document.getElementById( id );
		return field ? field.value.trim() : '';
	};

	const check = document.getElementById( 'ccczpay-check' );
	if ( check ) {
		check.addEventListener( 'click', () => {
			const lines = document.getElementById( 'ccczpay-check-lines' );
			if ( lines ) {
				lines.textContent = '';
			}
			say( '#ccczpay-check-result', cfg.i18n.checking, true );
			busy( check, true );
			const mode = document.getElementById( cfg.modeField );
			const body = { gateway: cfg.gateway, test: mode && ! mode.checked ? '0' : '1' };
			cfg.fields.forEach( ( name ) => {
				body[ name ] = value( cfg.prefix + name );
			} );
			post( 'check', body ).then( ( r ) => {
				const data = r.data || {};
				say( '#ccczpay-check-result', data.message || '', !! r.success );
				if ( lines && Array.isArray( data.lines ) ) {
					data.lines.forEach( ( text ) => {
						const li = document.createElement( 'li' );
						li.textContent = text;
						lines.appendChild( li );
					} );
				}
			} ).catch( () => say( '#ccczpay-check-result', cfg.i18n.network, false ) )
				.finally( () => busy( check, false ) );
		} );
	}

} )();
