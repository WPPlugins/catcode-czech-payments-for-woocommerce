/**
 * Remembers that the admin notice was dismissed (per user).
 */
( () => {
	'use strict';

	const cfg = window.catcodeCzPayNotice;
	if ( ! cfg ) {
		return;
	}

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '.catcode-czpay-notice .notice-dismiss' );
		if ( ! button ) {
			return;
		}
		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=catcode_czpay_dismiss_notice&nonce=' + encodeURIComponent( cfg.nonce ),
		} );
	} );
} )();
