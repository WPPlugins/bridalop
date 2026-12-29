/**
 * Gift card box on WooCommerce's block cart and checkout.
 *
 * Written against the scripts WooCommerce already loads, with no build step,
 * so this file is the source.
 */
( function ( wp, wc ) {
	const { createElement: el, Fragment, useEffect, useState } = wp.element;
	const { __ } = wp.i18n;
	const { decodeEntities } = wp.htmlEntities;
	const { ExperimentalDiscountsMeta, extensionCartUpdate } = wc.blocksCheckout;

	function GiftCards( { extensions, context } ) {
		const data = ( extensions && extensions.bridalop ) || {};
		const cards = data.cards || [];
		const onCheckout = context === 'woocommerce/checkout';

		const [ code, setCode ] = useState( '' );
		const [ message, setMessage ] = useState( '' );
		const [ busy, setBusy ] = useState( false );

		const checkoutFailed = wp.data.useSelect( ( select ) => {
			const store = onCheckout && select( 'wc/store/checkout' );

			return !! ( store && store.hasError() );
		}, [ onCheckout ] );

		function update( change, done ) {
			setBusy( true );
			setMessage( '' );

			extensionCartUpdate( { namespace: 'bridalop', data: change } )
				.then( () => done && done() )
				.catch( ( error ) => setMessage(
					( error && error.message && decodeEntities( error.message ) ) || __( "We couldn't check that gift card just now. Please try again.", 'bridalop' )
				) )
				.finally( () => setBusy( false ) );
		}

		// A card can be taken off while placing the order, when its balance
		// turns out to have changed. Show the total as it is now.
		useEffect( () => {
			if ( checkoutFailed && cards.length ) {
				extensionCartUpdate( { namespace: 'bridalop', data: {} } ).catch( () => {} );
			}
		}, [ checkoutFailed ] );

		if ( ! data.offered || ( ! onCheckout && ! cards.length ) ) {
			return null;
		}

		const apply = () => update( { code }, () => setCode( '' ) );

		return el( 'div', { className: 'bridalop-gift-card bridalop-gift-card--blocks wc-block-components-totals-wrapper' + ( onCheckout ? ' bridalop-gift-card--checkout' : '' ) },
			onCheckout && el( Fragment, null,
				el( 'label', { htmlFor: 'bridalop-gift-card-code' }, __( 'Gift card', 'bridalop' ) ),
				el( 'div', { className: 'bridalop-gift-card__row' },
					el( 'input', {
						id: 'bridalop-gift-card-code',
						type: 'text',
						value: code,
						autoComplete: 'off',
						autoCapitalize: 'characters',
						spellCheck: false,
						placeholder: __( 'Gift card code', 'bridalop' ),
						'aria-describedby': 'bridalop-gift-card-message',
						onChange: ( event ) => setCode( event.target.value ),
						onKeyDown: ( event ) => {
							// Enter here would place the order.
							if ( event.key === 'Enter' ) {
								event.preventDefault();
								if ( ! busy ) {
									apply();
								}
							}
						},
					} ),
					el( 'button', {
						type: 'button',
						className: 'wc-block-components-button wp-element-button',
						disabled: busy || ! code.trim(),
						onClick: apply,
					}, __( 'Apply', 'bridalop' ) )
				),
				el( 'p', { id: 'bridalop-gift-card-message', className: 'bridalop-gift-card__message', role: 'alert' }, message )
			),
			cards.map( ( card ) => el( 'div', { key: card.id, className: 'bridalop-gift-card__line' },
				el( 'span', null, card.label ),
				el( 'span', null,
					card.amount,
					el( 'button', {
						type: 'button',
						className: 'bridalop-gift-card__remove',
						'aria-label': card.removeLabel,
						disabled: busy,
						onClick: () => update( { remove: card.id } ),
					}, __( 'Remove', 'bridalop' ) )
				)
			) )
		);
	}

	wp.plugins.registerPlugin( 'bridalop-gift-cards', {
		scope: 'woocommerce-checkout',
		render: () => el( ExperimentalDiscountsMeta, null, el( GiftCards ) ),
	} );
} )( window.wp, window.wc );
