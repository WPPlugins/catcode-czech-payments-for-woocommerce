/**
 * Classic checkout: Apple Pay stays on the list only on devices that can pay with it.
 * The checkout redraws the payment box after every update, hence the event.
 */
( () => {
	'use strict';

	const canUseApplePay = () => {
		try {
			return !! window.ApplePaySession && window.ApplePaySession.canMakePayments();
		} catch ( e ) {
			return false;
		}
	};

	const apply = () => {
		if ( ! canUseApplePay() ) {
			return;
		}
		document.querySelectorAll( '[data-ccczpay-apple]' ).forEach( ( row ) => {
			row.hidden = false;
		} );
	};

	apply();
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout', apply );
	}
} )();
