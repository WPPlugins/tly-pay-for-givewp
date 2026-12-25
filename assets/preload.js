export function preload() {
	const url = window.tlypayGiveWpWidgetUrl;
	if (
		! url ||
		window.CryptoPay ||
		document.querySelector( 'script[data-tlypay-givewp]' )
	) {
		return;
	}
	const script = document.createElement( 'script' );
	script.dataset.tlypayGivewp = '1';
	script.src = url;
	script.async = true;
	script.referrerPolicy = 'no-referrer';
	document.head.appendChild( script );
}
