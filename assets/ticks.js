/**
 * One tick for all those of the page.
 */
document.querySelectorAll( '[data-openplug-ticks]' ).forEach( ( all ) => {
	const boxes = () => [ ...all.form.querySelectorAll( '[name="files[]"]' ) ];
	all.addEventListener( 'change', () => boxes().forEach( ( box ) => ( box.checked = all.checked ) ) );
	all.form.addEventListener( 'change', () => {
		const many = boxes().filter( ( box ) => box.checked ).length;
		all.checked = many > 0 && many === boxes().length;
		all.indeterminate = many > 0 && many < boxes().length;
	} );
} );
