/**
 * Gift card box on WooCommerce's classic cart and checkout.
 */
( function ( $ ) {
	const settings = window.bridalopGiftCards;
	let busy = false;

	function send( data, done ) {
		if ( busy ) {
			return;
		}
		busy = true;

		const $button = $( '[data-bridalop-apply]' ).prop( 'disabled', true );
		const $message = $( '#bridalop-gift-card-message' ).text( '' );

		$.post( settings.url, Object.assign( { security: settings.security }, data ) )
			.done( function ( answer ) {
				if ( answer && answer.success ) {
					done();
				} else {
					$message.text( ( answer && answer.data && answer.data.message ) || settings.failed );
				}
			} )
			.fail( function () {
				$message.text( settings.failed );
			} )
			.always( function () {
				busy = false;
				$button.prop( 'disabled', false );
			} );
	}

	function refresh() {
		// The checkout listens for one, the cart page for the other.
		$( document.body ).trigger( $( 'form.checkout' ).length ? 'update_checkout' : 'wc_update_cart' );
	}

	function apply() {
		const $code = $( '#bridalop-gift-card-code' );

		send( { code: $code.val() }, function () {
			$code.val( '' );
			refresh();
		} );
	}

	$( document.body )
		.on( 'click', '[data-bridalop-apply]', apply )
		.on( 'keydown', '#bridalop-gift-card-code', function ( event ) {
			// Enter here would place the order.
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				apply();
			}
		} )
		.on( 'click', '[data-bridalop-remove]', function () {
			send( { remove: $( this ).data( 'bridalop-remove' ) }, refresh );
		} );
} )( jQuery );
