( function () {
	'use strict';

	const decode = ( s ) => ( window.wp && window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities( s || '' ) : ( s || '' ) );
	const el = window.wp.element.createElement;

	[ 'cc_gopay', 'cc_comgate' ].forEach( ( name ) => {
		const settings = window.wc.wcSettings.getSetting( name + '_data', null );
		if ( ! settings || ! settings.title ) {
			return;
		}
		const label = decode( settings.title );


		const Content = function ( props ) {
			return el(
				'div',
				null,
				decode( settings.description ),
				null
			);
		};

		window.wc.wcBlocksRegistry.registerPaymentMethod( {
			name,
			label: el( 'span', null, label ),
			content: el( Content, null ),
			edit: el( Content, null ),
			canMakePayment: () => true,
			ariaLabel: label,
			supports: { features: settings.supports || [ 'products' ] },
		} );
	} );
} )();
