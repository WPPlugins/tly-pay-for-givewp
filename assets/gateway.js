import { createElement } from '@wordpress/element';

import { preload } from './preload';

const gateway = {
	id: 'tlypay_givewp',
	Fields() {
		// The markup is rendered and escaped by the same presenter as the legacy form.
		return createElement( 'div', {
			dangerouslySetInnerHTML: { __html: gateway.settings.markup },
		} );
	},
};

// GiveWP builds its registry before the donor selects a currency. A form whose
// default differs can still offer this gateway when the donor switches currency.
const { form, registeredGateways } = window.givewpDonationFormExports;
const settings = registeredGateways.find(
	( entry ) => entry.id === gateway.id
)?.settings;
const currencies = form?.currencySwitcherSettings || [];
if (
	settings &&
	( currencies.length > 1
		? currencies.some(
				( entry ) =>
					entry.id === settings.currency &&
					entry.gateways.includes( gateway.id )
		  )
		: form?.currency === settings.currency )
) {
	window.givewp.gateways.register( gateway );
	preload();
}
