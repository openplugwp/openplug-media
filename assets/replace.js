/**
 * The page that replaces a file: a look at the new one before, and the old one forgotten after.
 */
( () => {
	const form = document.querySelector( '[data-openplug-replace]' );
	if ( form ) {
		const box = form.querySelector( '[data-openplug-preview]' );
		const picture = box.querySelector( 'img' );
		form.elements.new.addEventListener( 'change', () => {
			const file = form.elements.new.files[ 0 ];
			box.hidden = ! file;
			if ( ! file ) {
				return;
			}
			URL.revokeObjectURL( picture.src );
			picture.hidden = ! file.type.startsWith( 'image/' );
			picture.src = picture.hidden ? '' : URL.createObjectURL( file ); // As a picture, nothing inside it runs.
			box.querySelector( 'span' ).textContent = file.name;
		} );
		form.addEventListener( 'submit', () => {
			const button = form.querySelector( '[type="submit"]' );
			button.textContent = button.dataset.busy;
			button.disabled = true;
		} );
		window.addEventListener( 'pageshow', ( event ) => event.persisted && window.location.reload() );
	}
	const fresh = document.getElementById( 'openplug-media-fresh' );
	if ( fresh ) {
		JSON.parse( fresh.textContent ).reduce( ( before, url ) => before.then( () => fetch( url, { cache: 'reload' } ).catch( () => {} ) ), Promise.resolve() );
	}
} )();
