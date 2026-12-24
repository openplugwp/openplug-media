/**
 * The folders beside the media library, and in the window that chooses a picture.
 */
/* global openplugMedia, jQuery, wp */
( ( data ) => {
	const words = data.words;
	const page = document.body.classList.contains( 'upload-php' ) ? document.querySelector( '.wrap' ) : null;
	const make = ( tag, attributes = {}, ...children ) => {
		const element = document.createElement( tag );
		Object.entries( attributes ).forEach( ( [ name, value ] ) => value !== false && value !== null && element.setAttribute( name, value === true ? '' : value ) );
		element.append( ...children );
		return element;
	};
	const say = ( text ) => wp.a11y?.speak( text, 'assertive' );
	const nameOf = ( id ) => data.folders.find( ( folder ) => folder.id === id )?.name ?? ( id === -1 || id === 0 ? words.loose : words.all );
	const library = () => wp.media?.frame?.state?.()?.get( 'library' );
	const inGrid = () => !! document.querySelector( '#wp-media-grid' );

	/* What is new goes in the open folder. */
	let open = Number( data.open ) || 0;
	const target = document.querySelector( '[data-openplug-target]' );
	const into = () => ( target ? Number( target.value ) : Math.max( 0, open ) );
	if ( window.wp?.Uploader ) {
		const before = wp.Uploader.prototype.init;
		wp.Uploader.prototype.init = function () {
			before.apply( this, arguments );
			this.uploader.bind( 'BeforeUpload', () => this.param( 'openplug_folder', page || target ? into() : 0 ) );
		};
	}
	if ( target ) {
		jQuery( () => window.uploader?.bind?.( 'BeforeUpload', ( uploader ) => {
			uploader.settings.multipart_params = { ...uploader.settings.multipart_params, openplug_folder: into() };
		} ) );
	}

	/* The window that chooses a picture: a menu, beside those of WordPress. */
	const views = window.wp?.media?.view;
	if ( views?.AttachmentsBrowser && views.AttachmentFilters && ! page ) {
		const Choice = views.AttachmentFilters.extend( {
			id: 'openplug-media-choice',
			createFilters() {
				this.filters = {
					all: { text: words.all, props: { openplug_folder: null }, priority: 1 },
					loose: { text: words.loose, props: { openplug_folder: -1 }, priority: 2 },
				};
				data.folders.forEach( ( folder, i ) => {
					this.filters[ `folder-${ folder.id }` ] = { text: '— '.repeat( folder.level ) + folder.name, props: { openplug_folder: folder.id }, priority: 10 + i };
				} );
			},
		} );
		const before = views.AttachmentsBrowser.prototype.createToolbar;
		views.AttachmentsBrowser.prototype.createToolbar = function () {
			before.apply( this, arguments );
			if ( data.folders.length && this.collection?.props ) {
				this.toolbar.set( 'openplugFolderLabel', new views.Label( { value: words.folders, attributes: { for: 'openplug-media-choice' }, priority: -72 } ).render() );
				this.toolbar.set( 'openplugFolder', new Choice( { controller: this.controller, model: this.collection.props, priority: -72 } ).render() );
			}
		};
	}
	if ( ! page ) {
		return;
	}

	/* The library: a tree beside it. */
	const panel = make( 'nav', { class: 'openplug-folders', 'aria-label': words.folders } );
	const memory = 'openplug-media-closed';
	const closed = new Set( JSON.parse( window.localStorage.getItem( memory ) || '[]' ) );
	const address = ( id ) => {
		const url = new URL( window.location.href );
		[ 'paged', 'item', 'openplug-moved' ].forEach( ( name ) => url.searchParams.delete( name ) );
		id ? url.searchParams.set( 'openplug_folder', id ) : url.searchParams.delete( 'openplug_folder' );
		return url.href;
	};

	const request = async ( values ) => {
		const body = new URLSearchParams( { action: 'openplug_media_folder', _ajax_nonce: data.nonce } );
		Object.entries( values ).forEach( ( [ name, value ] ) => [ value ].flat().forEach( ( one ) => body.append( Array.isArray( value ) ? `${ name }[]` : name, one ) ) );
		let answer;
		try {
			answer = await ( await fetch( data.url, { method: 'POST', credentials: 'same-origin', body } ) ).json();
		} catch {
			answer = {};
		}
		if ( ! answer.success ) {
			throw new Error( typeof answer.data === 'string' ? answer.data : words.failed );
		}
		Object.assign( data, { folders: answer.data.folders, all: answer.data.all, loose: answer.data.loose } );
		return answer.data;
	};

	const note = make( 'p', { class: 'openplug-folders-note', role: 'status' } );
	const tell = ( text, bad = false ) => {
		note.textContent = text;
		note.classList.toggle( 'is-bad', bad );
		say( text );
	};

	const row = ( id, name, count, level = 0, parent = false ) => {
		const link = make( 'a', { href: address( id ), 'data-folder': id, 'aria-current': id === open ? 'true' : false, draggable: id > 0 && data.arrange ? 'true' : 'false' }, make( 'span', {}, name ), make( 'span', { class: 'count', 'aria-label': words.files.replace( '%s', count ) }, String( count ) ) );
		const item = make( 'li', { style: `--level:${ level }` } );
		if ( parent ) {
			const toggle = make( 'button', { type: 'button', class: 'openplug-folders-toggle', 'aria-expanded': closed.has( id ) ? 'false' : 'true', 'aria-label': `${ words.show }: ${ name }` } );
			toggle.addEventListener( 'click', () => {
				closed.has( id ) ? closed.delete( id ) : closed.add( id );
				window.localStorage.setItem( memory, JSON.stringify( [ ...closed ] ) );
				draw();
				panel.querySelector( `[data-folder="${ id }"]` )?.parentNode.querySelector( 'button' )?.focus();
			} );
			item.append( toggle );
		}
		item.append( link );
		return item;
	};

	const draw = () => {
		const list = make( 'ul', {}, row( 0, words.all, data.all ), row( -1, words.loose, data.loose ) );
		const hidden = new Set();
		data.folders.forEach( ( folder ) => {
			if ( hidden.has( folder.parent ) || closed.has( folder.parent ) ) {
				hidden.add( folder.id );
				return;
			}
			list.append( row( folder.id, folder.name, folder.count, folder.level, data.folders.some( ( other ) => other.parent === folder.id ) ) );
		} );
		const tools = make( 'p', { class: 'openplug-folders-tools' } );
		if ( data.arrange ) {
			const button = ( text, act ) => {
				const element = make( 'button', { type: 'button', class: 'button button-small' }, text );
				element.addEventListener( 'click', act );
				tools.append( element, ' ' );
			};
			button( words.add, () => ask( null ) );
			if ( open > 0 ) {
				button( words.rename, () => ask( open ) );
				button( words.delete, () => askDelete( open ) );
			}
		}
		panel.replaceChildren( make( 'h2', {}, words.folders ), tools, note, list, make( 'p', { class: 'description' }, words.hint ) );
	};

	const refresh = () => {
		draw();
		if ( inGrid() ) {
			library()?.props.set( { ignore: Date.now() } ); // How WordPress asks for the list again.
		} else {
			window.location.assign( address( open ) );
		}
	};

	const show = ( id ) => {
		open = id;
		window.history.replaceState( null, '', address( id ) );
		library()?.props.set( { openplug_folder: id || null } );
		draw();
		panel.querySelector( `[data-folder="${ id }"]` )?.focus();
	};

	/* Small windows: a name, a question. */
	const dialog = ( content, button, act ) => {
		const wrong = make( 'p', { role: 'alert' } );
		const yes = make( 'button', { class: 'button button-primary', value: 'yes' }, button );
		const no = make( 'button', { type: 'button', class: 'button' }, words.cancel );
		const form = make( 'form', { method: 'dialog' }, ...content, wrong, make( 'p', {}, yes, ' ', no ) );
		const box = make( 'dialog', { class: 'openplug-folders-dialog' }, form );
		no.addEventListener( 'click', () => box.close() );
		box.addEventListener( 'close', () => box.remove() );
		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			yes.disabled = true;
			try {
				await act();
				box.close();
			} catch ( error ) {
				wrong.textContent = error.message;
				yes.disabled = false;
			}
		} );
		document.body.append( box );
		box.showModal();
		return no;
	};
	const ask = ( id ) => {
		const folder = data.folders.find( ( one ) => one.id === id );
		const name = make( 'input', { type: 'text', class: 'widefat', required: true, maxlength: 190, value: folder?.name ?? '' } );
		const parent = make( 'select', { class: 'widefat' }, make( 'option', { value: 0 }, words.top ) );
		const inside = new Set( id ? [ id ] : [] ); // Not in itself, nor in those inside it.
		data.folders.forEach( ( one ) => {
			if ( inside.has( one.id ) || inside.has( one.parent ) ) {
				inside.add( one.id );
				return;
			}
			parent.append( make( 'option', { value: one.id, selected: one.id === ( folder ? folder.parent : open ) }, '— '.repeat( one.level ) + one.name ) );
		} );
		dialog( [ make( 'p', {}, make( 'label', {}, words.name, name ) ), make( 'p', {}, make( 'label', {}, words.inside, parent ) ) ], words.save, async () => {
			const answer = await request( { do: id ? 'change' : 'add', id: id ?? 0, name: name.value, parent: parent.value } );
			closed.delete( Number( parent.value ) );
			id ? draw() : inGrid() ? show( answer.done ) : window.location.assign( address( answer.done ) );
		} );
		name.focus();
	};
	const askDelete = ( id ) => dialog( [ make( 'p', {}, words.question.replace( '%s', nameOf( id ) ) ) ], words.delete, async () => {
		await request( { do: 'delete', id } );
		if ( inGrid() ) {
			show( 0 );
		} else {
			window.location.assign( address( 0 ) );
		}
	} ).focus();

	panel.addEventListener( 'click', ( event ) => {
		const link = event.target.closest( '[data-folder]' );
		if ( link && inGrid() && library() && ! event.metaKey && ! event.ctrlKey && ! event.shiftKey ) {
			event.preventDefault();
			show( Number( link.dataset.folder ) );
		}
	} );

	/* Dragging: files into a folder, a folder into another. */
	let dragged = null;
	document.addEventListener( 'pointerdown', ( event ) => {
		const thing = event.target.closest?.( '.attachments .attachment, #the-list tr' );
		if ( thing && ! event.target.closest( 'input, select, textarea' ) ) {
			thing.draggable = true;
		}
	} );
	document.addEventListener( 'dragstart', ( event ) => {
		const folder = event.target.closest?.( '[data-folder][draggable="true"]' );
		const tile = event.target.closest?.( '.attachments .attachment' );
		const line = event.target.closest?.( '#the-list tr' );
		if ( folder ) {
			dragged = { folder: Number( folder.dataset.folder ) };
		} else if ( tile ) {
			const chosen = [ ...document.querySelectorAll( '.media-frame.mode-select .attachment.selected' ) ];
			dragged = { files: ( chosen.includes( tile ) ? chosen : [ tile ] ).map( ( one ) => Number( one.dataset.id ) ) };
		} else if ( line ) {
			const box = line.querySelector( '[name="media[]"]' );
			const chosen = [ ...document.querySelectorAll( '#the-list [name="media[]"]:checked' ) ];
			dragged = { files: ( box?.checked ? chosen.map( ( one ) => one.value ) : [ line.id.replace( 'post-', '' ) ] ).map( Number ) };
		} else {
			return;
		}
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData( 'text/plain', '' );
		if ( dragged.files ) {
			const sign = make( 'span', { class: 'openplug-folders-drag' }, words.files.replace( '%s', dragged.files.length ) );
			document.body.append( sign );
			event.dataTransfer.setDragImage( sign, 0, 0 );
			setTimeout( () => sign.remove() );
		}
	} );
	const clear = () => panel.querySelectorAll( '.is-over' ).forEach( ( one ) => one.classList.remove( 'is-over' ) );
	const place = ( event ) => {
		const link = event.target.closest?.( '.openplug-folders [data-folder]' );
		const id = link ? Number( link.dataset.folder ) : null;
		return link && ( dragged.files ? id !== 0 : id !== -1 && id !== dragged.folder ) ? link : null;
	};
	[ 'dragenter', 'dragover' ].forEach( ( type ) => document.addEventListener( type, ( event ) => {
		if ( ! dragged ) {
			return;
		}
		event.stopPropagation(); // WordPress would take it for a file from the computer.
		clear();
		const link = place( event );
		if ( link ) {
			event.preventDefault();
			link.classList.add( 'is-over' );
		}
	}, true ) );
	document.addEventListener( 'dragend', () => {
		dragged = null;
		clear();
	} );
	document.addEventListener( 'drop', async ( event ) => {
		if ( ! dragged ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		const link = place( event );
		const what = dragged;
		dragged = null;
		clear();
		if ( ! link ) {
			return;
		}
		const id = Math.max( 0, Number( link.dataset.folder ) );
		try {
			await request( what.files ? { do: 'put', files: what.files, id } : { do: 'move', id: what.folder, parent: id } );
			what.files ? refresh() : draw();
			tell( words.moved.replace( '%s', what.files || id ? nameOf( id ) : words.all ) );
		} catch ( error ) {
			tell( error.message, true );
		}
	}, true );

	page.classList.add( 'openplug-has-folders' );
	page.append( panel );
	draw();
	jQuery( () => {
		document.getElementById( 'openplug-folder' )?.classList.add( 'openplug-folder-narrow' ); // The tree does the same, except on a phone.
		if ( open && inGrid() ) {
			const wait = setInterval( () => {
				if ( library() ) {
					clearInterval( wait );
					library().props.set( { openplug_folder: open } );
				}
			}, 50 );
			setTimeout( () => clearInterval( wait ), 10000 );
		}
	} );
} )( openplugMedia );
