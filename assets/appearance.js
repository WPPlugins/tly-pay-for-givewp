( function () {
	const panel = document.getElementById( 'tlypay-givewp-appearance' );
	if ( ! panel ) {
		return;
	}
	// In checkout order: the tiles are grouped by whether the store accepts the coin.
	const coins = Array.from(
		panel.querySelectorAll( 'input[name="tlypay_givewp_marks[]"]' )
	).sort(
		( a, b ) =>
			( Number( a.dataset.order ) || 0 ) -
			( Number( b.dataset.order ) || 0 )
	);
	const form = panel.closest( 'form' );
	const names = form.querySelector(
		'input[type="checkbox"][name="tlypay_givewp_names"]'
	);
	const preview = document.getElementById( 'tlypay-givewp-preview' );
	// One preview per donation form generation whose payment method label differs.
	const bodies = Array.from(
		preview.querySelectorAll( '.tlypay-givewp-preview__body' )
	);
	const none = document.getElementById( 'tlypay-givewp-none' );
	const text = JSON.parse( preview.dataset.names );

	// Joins a list the way wp_sprintf( '%l' ) does on the server, with the joiners of this locale.
	function list( items ) {
		if ( items.length < 3 ) {
			return items.join( text.betweenOnlyTwo );
		}
		return (
			items.slice( 0, -1 ).join( text.between ) +
			text.betweenLastTwo +
			items[ items.length - 1 ]
		);
	}

	// The sentence under the title: the icons shown, or the coins the store accepts without any.
	function coinNames( selected ) {
		const named = selected.length
			? selected
			: coins.filter( ( coin ) => coin.dataset.accepted === '1' );
		if ( ! named.length ) {
			return text.fallback;
		}
		return String( text.pattern ).replace( '%l', () =>
			list( named.map( ( coin ) => coin.value.toUpperCase() ) )
		);
	}

	function element( tag, className, content ) {
		const node = document.createElement( tag );
		node.className = className;
		if ( content !== undefined ) {
			node.textContent = content;
		}
		return node;
	}

	// Rebuilds each preview the way the donation form shows the method: label, icons, then the sentence.
	function update() {
		const selected = coins.filter( ( coin ) => coin.checked );
		bodies.forEach( ( body ) => {
			const icons = element( 'span', 'tlypay-givewp-preview__icons' );
			selected.forEach( ( coin ) => {
				const img = document.createElement( 'img' );
				img.src = coin.dataset.src;
				img.alt = coin.value.toUpperCase();
				img.width = img.height = 24;
				icons.append( img );
			} );
			body.replaceChildren();
			if ( body.dataset.form ) {
				body.append(
					element(
						'span',
						'tlypay-givewp-preview__form',
						body.dataset.form
					)
				);
			}
			body.append(
				element(
					'strong',
					'tlypay-givewp-preview__title',
					body.dataset.title
				),
				icons
			);
			if ( names.checked ) {
				body.append(
					element(
						'small',
						'tlypay-givewp-preview__names',
						coinNames( selected )
					)
				);
			}
		} );
		if ( none ) {
			none.hidden = selected.length > 0;
		}
	}
	form.addEventListener( 'input', update );

	// Sync submits its own form and reloads the page; until then the button shows it is working.
	const sync = document.getElementById( 'tlypay-givewp-sync' );
	const syncForm = document.getElementById( 'tlypay-givewp-appearance-sync' );
	if ( sync && syncForm ) {
		syncForm.addEventListener( 'submit', () => {
			sync.disabled = true;
		} );
		// A page restored from the back/forward cache is no longer submitting.
		window.addEventListener( 'pageshow', ( event ) => {
			if ( event.persisted ) {
				sync.disabled = false;
			}
		} );
	}
} )();
