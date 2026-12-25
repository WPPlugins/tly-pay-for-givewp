/**
 * Opens the TLY Pay consent page in a popup and returns the result to this tab.
 *
 * The app window is cross-origin and severs its opener, so the callback page
 * (same origin as this tab) loads this same script with `config.result` and
 * relays the result through BroadcastChannel and localStorage instead. When
 * the popup is blocked the form submits and the Plugins screen row link
 * navigates normally. The app's Cross-Origin-Opener-Policy also hides the
 * popup state (`popup.closed` turns true while it is still open), so this tab
 * only waits for the relayed result.
 */
( function () {
	const config = window.tlypayGiveWpConnect;
	if ( ! config ) {
		return;
	}

	function resultUrl( result, retry ) {
		const url = new URL( config.settingsUrl, window.location.href );
		url.searchParams.set( 'tly_result', result );
		url.searchParams.set( 'tly_retry', retry || '' );
		return url.href;
	}

	function handle( message ) {
		if (
			! message ||
			message.type !== 'tlypay-givewp-connect-result' ||
			typeof message.result !== 'string'
		) {
			return;
		}
		window.location.assign(
			resultUrl(
				message.result,
				typeof message.retry === 'string' ? message.retry : ''
			)
		);
	}

	function broadcast( message ) {
		try {
			new window.BroadcastChannel( config.channel ).postMessage(
				message
			);
		} catch {
			// Relay through storage below.
		}
		try {
			window.localStorage.setItem(
				config.storageKey,
				JSON.stringify( { ...message, at: Date.now() } )
			);
		} catch {
			// Storage may be unavailable; the result link still works.
		}
	}

	// The popup result page carries the server-side result: relay it and close.
	if ( config.result ) {
		broadcast( config.result );
		try {
			window.close();
		} catch {
			// The page keeps its return link when closing is refused.
		}
		// The server could not tell the window (an expired return): one still
		// open after closing is a normal tab and goes on to the settings page.
		if ( config.fallbackUrl ) {
			window.setTimeout(
				() => window.location.replace( config.fallbackUrl ),
				400
			);
		}
		return;
	}

	// A popup that landed on the settings page itself still reports back and closes.
	const params = new URLSearchParams( window.location.search );
	if ( window.name === config.windowName && params.has( 'tly_result' ) ) {
		broadcast( {
			type: 'tlypay-givewp-connect-result',
			result: params.get( 'tly_result' ) || '',
			retry: params.get( 'tly_retry' ) || '',
		} );
		try {
			window.close();
		} catch {
			// The page keeps its return link when closing is refused.
		}
		return;
	}

	if ( 'BroadcastChannel' in window ) {
		new window.BroadcastChannel( config.channel ).onmessage = ( event ) =>
			handle( event.data );
	}
	window.addEventListener( 'storage', ( event ) => {
		if ( event.key !== config.storageKey || ! event.newValue ) {
			return;
		}
		try {
			handle( JSON.parse( event.newValue ) );
		} catch {
			// Ignore foreign storage values.
		}
	} );

	const form = document.getElementById( 'tlypay-givewp-connect-form' );
	const links = document.querySelectorAll( '.tlypay-givewp-connect-link' );
	if ( ! form && links.length === 0 ) {
		return;
	}
	const status = document.getElementById( 'tlypay-givewp-connect-status' );

	function openPopup( event ) {
		const popup = window.open(
			config.connectUrl,
			config.windowName,
			config.features
		);
		if ( ! popup ) {
			return;
		}
		event.preventDefault();
		if ( status ) {
			status.hidden = false;
		}
		popup.focus();
	}

	if ( form ) {
		form.addEventListener( 'submit', openPopup );
	}
	links.forEach( ( link ) => link.addEventListener( 'click', openPopup ) );
} )();
