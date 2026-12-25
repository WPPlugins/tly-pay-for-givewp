import { preload } from './preload';

preload();

function update( form ) {
	const marker = form?.querySelector( '[data-tlypay-givewp-levels]' );
	const option = form?.querySelector(
		'[name="payment-mode"][value="tlypay_givewp"]'
	);
	if ( ! marker || ! option ) {
		return;
	}
	const values = new window.FormData( form );
	const levels = JSON.parse( marker.dataset.tlypayGivewpLevels );
	const recurring = Boolean(
		values.get( 'give-recurring-period' ) ||
			levels[ values.get( 'give-price-id' ) || '0' ]
	);
	option.disabled = recurring;
	option.closest( 'li' ).hidden = recurring;
	if ( recurring && option.checked ) {
		option.checked = false;
		form.querySelector( '[name="payment-mode"]:enabled' )?.click();
	} else if (
		! recurring &&
		! form.querySelector( '[name="payment-mode"]:checked' )
	) {
		option.click();
	}
}
document.addEventListener( 'change', ( event ) =>
	update( event.target.closest( 'form' ) )
);
document.addEventListener( 'click', ( event ) => {
	const form = event.target.closest( 'form' );
	if ( form ) {
		window.setTimeout( () => update( form ), 0 );
	}
} );
document
	.querySelectorAll( '[data-tlypay-givewp-levels]' )
	.forEach( ( marker ) => update( marker.closest( 'form' ) ) );
