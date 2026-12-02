/**
 * Thank-you page of an order the provider has not confirmed yet: asks the shop every few
 * seconds (the shop asks the provider) and reloads the page once the payment is settled.
 */
( () => {
	'use strict';

	const cfg = window.catcodeCzPayPending;
	if ( ! cfg || ! cfg.statusUrl ) {
		return;
	}

	const box = document.querySelector( '.ccczpay-pending' );
	let tries = 0;

	const show = ( text ) => {
		if ( box && text ) {
			box.textContent = text;
		}
	};

	function next() {
		if ( tries >= cfg.maxTries ) {
			show( cfg.i18n.slow );
			return;
		}
		window.setTimeout( tick, cfg.interval );
	}

	function tick() {
		tries += 1;
		window.fetch( cfg.statusUrl, { credentials: 'same-origin', cache: 'no-store' } )
			.then( ( response ) => response.json() )
			.then( ( data ) => {
				if ( data && data.paid ) {
					show( cfg.i18n.paid );
					window.location.reload();
					return;
				}
				if ( data && data.failed ) {
					show( cfg.i18n.failed );
					window.location.reload();
					return;
				}
				next();
			} )
			.catch( next );
	}

	next();
} )();
