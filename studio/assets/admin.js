/**
 * Aperture Core admin script.
 *
 * Loaded only on Aperture Core admin screens (see Admin::enqueue_admin_assets).
 * Dependency-free vanilla JS. Every control here is a progressive
 * enhancement: the underlying native form fields remain fully functional
 * when this script does not run.
 */
( function () {
	'use strict';

	const AVATAR_SVG =
		'<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false"><path d="M10 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0 2c-3.31 0-8 1.67-8 5v1h16v-1c0-3.33-4.69-5-8-5z"/></svg>';

	function avatarFallback() {
		const fallback = document.createElement( 'span' );
		fallback.className = 'aperture-picker-avatar-fallback';
		fallback.setAttribute( 'aria-hidden', 'true' );
		fallback.innerHTML = AVATAR_SVG;
		return fallback;
	}

	/**
	 * Avatar visual for one picker option.
	 *
	 * Returns null for the empty-value (unassigned) option so it renders no
	 * image at all. User options get their Gravatar when it loads; when the
	 * URL is empty or the image fails (offline / Gravatar unreachable), the
	 * <img> is swapped for an inline SVG silhouette so a broken-image icon
	 * never appears.
	 * @param {HTMLOptionElement} option The select option to render an avatar for.
	 * @return {HTMLElement|null} The avatar element, or null for the unassigned option.
	 */
	function avatarNode( option ) {
		if ( ! option.value || '0' === option.value ) {
			return null;
		}
		const url = option.getAttribute( 'data-avatar' ) || '';
		if ( ! url ) {
			return avatarFallback();
		}
		const img = document.createElement( 'img' );
		img.alt = '';
		img.width = 20;
		img.height = 20;
		img.addEventListener( 'error', function () {
			if ( img.parentNode ) {
				img.parentNode.replaceChild( avatarFallback(), img );
			}
		} );
		img.src = url;
		return img;
	}

	function initPicker( select ) {
		const options = Array.prototype.slice.call( select.options );
		if ( ! options.length ) {
			return;
		}

		const wrapper = document.createElement( 'div' );
		wrapper.className = 'aperture-picker';
		select.parentNode.insertBefore( wrapper, select );
		wrapper.appendChild( select );

		const toggle = document.createElement( 'button' );
		toggle.type = 'button';
		toggle.className = 'aperture-picker-toggle';
		toggle.setAttribute( 'aria-haspopup', 'listbox' );
		toggle.setAttribute( 'aria-expanded', 'false' );

		const popover = document.createElement( 'div' );
		popover.className = 'aperture-picker-popover';
		popover.hidden = true;

		const search = document.createElement( 'input' );
		search.type = 'search';
		search.className = 'aperture-picker-search';
		search.setAttribute( 'aria-label', 'Search users' );

		const list = document.createElement( 'ul' );
		list.className = 'aperture-picker-list';
		list.setAttribute( 'role', 'listbox' );

		const items = options.map( function ( option ) {
			const li = document.createElement( 'li' );
			li.className = 'aperture-picker-item';
			li.setAttribute( 'role', 'option' );
			li.dataset.value = option.value;
			li.dataset.search = (
				( option.getAttribute( 'data-name' ) || option.textContent ) +
				' ' +
				( option.getAttribute( 'data-meta' ) || '' )
			).toLowerCase();

			const itemAvatar = avatarNode( option );
			if ( itemAvatar ) {
				li.appendChild( itemAvatar );
			}

			const text = document.createElement( 'span' );
			text.className = 'aperture-picker-item-text';
			const name = document.createElement( 'span' );
			name.textContent =
				option.getAttribute( 'data-name' ) || option.textContent;
			text.appendChild( name );
			const meta = option.getAttribute( 'data-meta' ) || '';
			if ( meta ) {
				const metaEl = document.createElement( 'span' );
				metaEl.className = 'aperture-picker-item-meta';
				metaEl.textContent = meta;
				text.appendChild( metaEl );
			}
			li.appendChild( text );

			const check = document.createElement( 'span' );
			check.className = 'aperture-picker-check';
			check.setAttribute( 'aria-hidden', 'true' );
			check.textContent = '✓';
			li.appendChild( check );

			list.appendChild( li );
			return li;
		} );

		popover.appendChild( search );
		popover.appendChild( list );
		wrapper.appendChild( toggle );
		wrapper.appendChild( popover );

		function selectedItem() {
			for ( let i = 0; i < items.length; i++ ) {
				if ( items[ i ].dataset.value === select.value ) {
					return items[ i ];
				}
			}
			return items[ 0 ];
		}

		function syncToggle() {
			let current = null;
			for ( let i = 0; i < options.length; i++ ) {
				if ( options[ i ].value === select.value ) {
					current = options[ i ];
					break;
				}
			}
			toggle.textContent = '';
			if ( current ) {
				const toggleAvatar = avatarNode( current );
				if ( toggleAvatar ) {
					toggle.appendChild( toggleAvatar );
				}
				const label = document.createElement( 'span' );
				label.textContent =
					current.getAttribute( 'data-name' ) || current.textContent;
				toggle.appendChild( label );
			}
			items.forEach( function ( li ) {
				li.classList.toggle(
					'is-selected',
					li.dataset.value === select.value
				);
				li.setAttribute(
					'aria-selected',
					li.dataset.value === select.value ? 'true' : 'false'
				);
			} );
		}

		function visibleItems() {
			return items.filter( function ( li ) {
				return ! li.hidden;
			} );
		}

		function setActive( li ) {
			items.forEach( function ( item ) {
				item.classList.toggle( 'is-active', item === li );
			} );
			if ( li ) {
				li.scrollIntoView( { block: 'nearest' } );
			}
		}

		function open() {
			search.value = '';
			items.forEach( function ( li ) {
				li.hidden = false;
			} );
			popover.hidden = false;
			toggle.setAttribute( 'aria-expanded', 'true' );
			setActive( selectedItem() );
			search.focus();
		}

		function close() {
			popover.hidden = true;
			toggle.setAttribute( 'aria-expanded', 'false' );
		}

		function choose( li ) {
			if ( ! li ) {
				return;
			}
			select.value = li.dataset.value;
			syncToggle();
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			close();
			toggle.focus();
		}

		toggle.addEventListener( 'click', function () {
			if ( popover.hidden ) {
				open();
			} else {
				close();
			}
		} );

		search.addEventListener( 'input', function () {
			const needle = search.value.trim().toLowerCase();
			items.forEach( function ( li ) {
				li.hidden =
					needle !== '' && li.dataset.search.indexOf( needle ) === -1;
			} );
			const visible = visibleItems();
			setActive( visible.length ? visible[ 0 ] : null );
		} );

		popover.addEventListener( 'keydown', function ( event ) {
			const visible = visibleItems();
			let currentIndex = -1;
			visible.forEach( function ( li, idx ) {
				if ( li.classList.contains( 'is-active' ) ) {
					currentIndex = idx;
				}
			} );
			if ( 'ArrowDown' === event.key ) {
				event.preventDefault();
				if ( visible.length ) {
					setActive(
						visible[
							Math.min( currentIndex + 1, visible.length - 1 )
						]
					);
				}
			} else if ( 'ArrowUp' === event.key ) {
				event.preventDefault();
				if ( visible.length ) {
					setActive( visible[ Math.max( currentIndex - 1, 0 ) ] );
				}
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();
				if ( currentIndex >= 0 ) {
					choose( visible[ currentIndex ] );
				}
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				close();
				toggle.focus();
			}
		} );

		items.forEach( function ( li ) {
			li.addEventListener( 'click', function () {
				choose( li );
			} );
			li.addEventListener( 'mousemove', function () {
				setActive( li );
			} );
		} );

		document.addEventListener( 'click', function ( event ) {
			if ( ! popover.hidden && ! wrapper.contains( event.target ) ) {
				close();
			}
		} );

		syncToggle();
		// Hide the native select only now that the enhancement is live;
		// without JS it stays visible and fully functional.
		select.classList.add( 'aperture-picker-native-hidden' );
	}

	document
		.querySelectorAll( 'select.aperture-user-picker' )
		.forEach( initPicker );

	// Add New Project: collapse the price row when "No payment required" is
	// chosen. The row is rendered visible by the server; visibility is a
	// presentation detail only and the server ignores it.
	const priceRow = document.getElementById( 'aperture-price-row' );
	const terms = document.querySelectorAll( 'input[name="payment_required"]' );
	if ( priceRow && terms.length ) {
		const syncPriceRow = function () {
			const noPayment = document.querySelector(
				'input[name="payment_required"]:checked'
			);
			priceRow.style.display =
				noPayment && '0' === noPayment.value ? 'none' : '';
		};
		terms.forEach( function ( radio ) {
			radio.addEventListener( 'change', syncPriceRow );
		} );
		syncPriceRow();
	}
} )();

( function () {
	'use strict';

	const viewer = document.querySelector( '.ap-viewer' );
	let links;
	if ( ! viewer || typeof viewer.showModal !== 'function' ) {
		return;
	}

	const stage = viewer.querySelector( '.ap-viewer-stage' );
	const error = stage.querySelector( 'p' );
	const title = viewer.querySelector( '#ap-viewer-title' );
	const comment = viewer.querySelector( '.ap-viewer-caption p' );
	let current = -1;

	// Move the existing image so opening it does not request the private file again.
	function restore() {
		const image = stage.querySelector( 'img' );
		if ( image ) {
			image.hidden = false;
			links[ current ].appendChild( image );
			links[ current ].style.removeProperty( 'aspect-ratio' );
		}
	}

	function show( index ) {
		restore();
		current = ( index + links.length ) % links.length;
		const link = links[ current ];
		const image = link.querySelector( 'img' );
		const width = image.getAttribute( 'width' );
		const height = image.getAttribute( 'height' );
		link.style.aspectRatio = width + ' / ' + height;
		error.hidden = true;
		stage.appendChild( image );
		if ( image.complete && ! image.naturalWidth ) {
			image.hidden = true;
			error.hidden = false;
		}
		title.href = link.href;
		title.textContent = image.alt;
		viewer.querySelector( '.ap-viewer-size' ).textContent = width + ' × ' + height;
		viewer.querySelector( '.ap-viewer-position' ).textContent = ( current + 1 ) + ' / ' + links.length;
		comment.textContent = link.dataset.comment;
		comment.hidden = ! comment.textContent;
	}

	stage.addEventListener( 'error', function ( event ) {
		event.target.hidden = true;
		error.hidden = false;
	}, true );

	document.querySelectorAll( 'a.ap-preview' ).forEach( function ( link ) {
		link.setAttribute( 'aria-haspopup', 'dialog' );
	} );
	document.addEventListener( 'click', function ( event ) {
		const link = event.target.closest( 'a.ap-preview' );
		if ( ! link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) {
			return;
		}
		event.preventDefault();
		// Snapshot on open so completed uploads can safely update the grid.
		links = Array.from( document.querySelectorAll( 'a.ap-preview' ) ).filter( ( preview ) => ! preview.closest( '[hidden]' ) );
		viewer.querySelectorAll( '[data-step]' ).forEach( function ( button ) {
			button.hidden = links.length === 1;
		} );
		viewer.hidden = false;
		viewer.showModal();
		show( links.indexOf( link ) );
	} );

	viewer.querySelectorAll( '[data-step]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			show( current + Number( button.dataset.step ) );
		} );
	} );
	viewer.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'ArrowLeft' || event.key === 'ArrowRight' ) {
			event.preventDefault();
			show( current + ( event.key === 'ArrowLeft' ? -1 : 1 ) );
		}
	} );
	viewer.querySelector( '.ap-viewer-close' ).addEventListener( 'click', function () {
		viewer.close();
	} );
	viewer.addEventListener( 'close', restore );
} )();

( function () {
	'use strict';

	if ( ! window.crypto || ! crypto.getRandomValues || ! window.XMLHttpRequest || ! window.FormData ) {
		return;
	}

	// One shared queue, including the separate forms on Match Finals.
	const pending = [];
	const finals = new Map();
	const panel = document.querySelector( '.ap-final-batch' );
	let active = false;

	function element( tag, className, text ) {
		const node = document.createElement( tag );
		node.className = className;
		node.textContent = text || '';
		return node;
	}

	function display( form, asset ) {
		const link = element( 'a', 'ap-preview' );
		const image = document.createElement( 'img' );
		link.href = asset.preview_url;
		link.setAttribute( 'aria-haspopup', 'dialog' );
		link.dataset.comment = '';
		image.alt = asset.label;
		image.width = asset.width;
		image.height = asset.height;
		image.loading = 'lazy';
		image.decoding = 'async';
		image.src = link.href;
		link.append( image );

		const badge = document.querySelector( '.nav-tab-active .aperture-tab-badge' );
		const row = form.closest( 'tr' );
		if ( row ) {
			const cell = row.cells[ 1 ];
			// A delayed retry of a previous edit must not replace a newer match.
			if ( Number( cell.dataset.assetId ) >= asset.id ) {
				return;
			}
			cell.dataset.assetId = asset.id;
			link.dataset.comment = row.querySelector( '.ap-preview' ).dataset.comment;
			cell.replaceChildren( link, asset.label );
			if ( badge ) {
				const matched = document.querySelectorAll( '.ap-matches td:nth-child(2) .ap-preview' ).length;
				badge.textContent = '(' + matched + '/' + document.querySelectorAll( '.ap-matches tbody tr' ).length + ')';
			}
			form.querySelector( '[type=submit]' ).textContent = 'Replace Final';
			return;
		}

		let grid = document.querySelector( '.ap-proof-grid' );
		if ( ! grid ) {
			grid = element( 'div', 'ap-proof-grid' );
			document.querySelector( '.ap-proof-empty' ).replaceWith( grid );
		}
		if ( grid.querySelector( '[data-asset-id="' + asset.id + '"]' ) ) {
			return;
		}
		const card = element( 'article', 'ap-proof-card' );
		card.dataset.assetId = asset.id;
		const info = element( 'div', 'ap-proof-info' );
		const badges = element( 'div', 'ap-proof-badges' );
		badges.append( element( 'span', '', 'Not selected' ), element( 'span', '', 'No final matched' ) );
		info.append( element( 'strong', '', asset.label ), element( 'span', '', 'Proof #' + asset.id +
			' · ' + asset.width + '×' + asset.height + ' · ' + Math.round( asset.byte_size / 1024 ) + ' KB' ), badges );
		card.append( link, info );
		card.dataset.selected = '0';
		card.dataset.commented = '0';
		card.dataset.hasFinal = '0';
		const controls = document.querySelector( '#ap-remove-controls' );
		if ( controls ) {
			const actions = controls.content.cloneNode( true );
			actions.querySelectorAll( '[name="asset_ids[]"]' ).forEach( ( field ) => { field.value = asset.id; } );
			card.append( actions );
		}
		grid.append( card );
		document.dispatchEvent( new Event( 'aperture-proof-added' ) );
		document.querySelector( '.ap-proof-count' ).textContent = grid.children.length;
		if ( badge ) {
			badge.textContent = '(' + grid.children.length + ')';
		}
		const invite = document.querySelector( 'input[value=aperture_publish_invite]' );
		if ( invite ) {
			invite.form.querySelector( '[type=submit]' ).disabled = false;
		}
	}

	function next() {
		if ( ! active && ! pending.length && panel && finals.size ) {
			reviewMatches();
		}
		if ( active || ! pending.length ) {
			return;
		}
		active = true;
		const item = pending.shift();
		const xhr = new XMLHttpRequest();
		item.progress.value = 0;
		item.xhr = xhr;
		item.state( 'uploading', 'Uploading' );
		const data = new FormData( item.form );
		data.set( 'assets[]', item.file );
		data.delete( 'workstation_prepared' );
		if ( item.prepared ) {
			data.set( 'workstation_prepared', '1' );
		}
		data.set( 'response_format', 'json' );
		data.set( 'upload_operation', item.operation );
		if ( item.expectedFinal !== undefined ) {
			data.set( 'expected_final_id', item.expectedFinal );
		}
		xhr.open( 'POST', item.form.getAttribute( 'action' ) );
		xhr.responseType = 'json';
		xhr.timeout = 180000;
		xhr.upload.onprogress = function ( event ) {
			if ( event.lengthComputable ) {
				item.progress.value = event.loaded / event.total;
			}
		};
		xhr.upload.onload = function () {
			item.progress.removeAttribute( 'value' );
			item.state( 'processing', 'Processing' );
		};
		xhr.onabort = function () {
			item.state( 'cancelled', 'Cancelled · Save unconfirmed' );
		};
		xhr.onloadend = function () {
			item.xhr = null;
			const result = xhr.response;
			try {
				if ( result && result.status === 'uploaded' && result.asset ) {
					item.state( 'uploaded', result.reconciled ? 'Uploaded (verified)' : 'Uploaded' );
					item.warning.textContent = { exact: 'Identical photo already saved', filename: 'Repeated filename' }[ result.duplicate_kind ] || '';
					item.file = null;
					display( item.form, result.asset );
				} else if ( item.row.dataset.state !== 'cancelled' ) {
					if ( result && result.status === 'failed' ) {
						item.state( 'failed', result.message );
						if ( result.code === 'asset_removed' || result.code === 'final_changed' ) {
							item.file = null;
							item.row.querySelector( 'button' ).hidden = true;
						}
					} else if ( xhr.status === 403 || xhr.status === 405 ) {
						item.state( 'failed', 'Access denied. Refresh and check the project round.' );
					} else if ( xhr.status === 413 ) {
						item.state( 'failed', 'File too large for this host.' );
					} else {
						item.state( 'uncertain', 'Save unconfirmed' );
					}
				}
			} finally {
				active = false;
				next();
			}
		};
		xhr.send( data );
	}

	const names = new Set();
	document.querySelectorAll( '.ap-proof-grid img, .ap-matches td:nth-child(2) img' ).forEach( function ( image ) {
		names.add( image.alt.toLowerCase() );
	} );

	function bindDrop( form, choose ) {
		form.ondragover = function ( event ) {
			event.preventDefault();
			form.classList.add( 'ap-over' );
		};
		form.ondragleave = function () { form.classList.remove( 'ap-over' ); };
		form.ondrop = function ( event ) {
			event.preventDefault();
			form.classList.remove( 'ap-over' );
			choose( event.dataTransfer.files );
		};
	}

	document.querySelectorAll( 'form.ap-upload' ).forEach( function ( form ) {
		const input = form.querySelector( '[type=file]' );
		const submit = form.querySelector( '[type=submit]' );
		const list = element( 'ol', 'ap-queue' );
		const bytes = Number( form.dataset.maxBytes );
		const limits = ( bytes % 1048576 ? bytes.toLocaleString() + ' bytes' : bytes / 1048576 + ' MiB' ) + ' · ' + Number( form.dataset.maxPixels ) / 1000000 + ' MP per photo';
		const hint = element( 'p', 'description', ( input.multiple ? 'Drop proofs here or choose files. ' : '' ) + limits );
		const ready = [];
		form.append( hint, list );
		form.classList.add( 'ap-drop' );
		input.required = false;
		submit.disabled = true;

		const match = form.closest( '.ap-matches tr' );
		const proof = match && match.cells[ 0 ].querySelector( 'img' );
		const id = form.elements.parent_asset_id && form.elements.parent_asset_id.value;
		const target = proof && proof.alt + ' (#' + id + ')';
		if ( proof && id ) {
			finals.set( id, { name: proof.alt, label: target, cell: match.cells[ 1 ], form, limits, add } );
		}

		function add( file, batchList, prepared = form.elements.workstation_prepared.checked ) {
			const row = element( 'li', '' );
			const label = element( 'span', '', file.name );
			const warning = element( 'small', '' );
			const message = element( 'span', 'ap-result' );
			message.setAttribute( 'role', 'status' );
			const progress = document.createElement( 'progress' );
			progress.setAttribute( 'aria-label', file.name );
			const button = element( 'button', 'button button-small', 'Cancel' );
			button.type = 'button';
			label.append( warning );
			row.append( label, progress, message, button );
			if ( batchList ) {
				label.append( element( 'span', 'ap-destination', ' → ' + target ) );
			}
			( batchList || list ).append( row );
			function state( name, text ) {
				row.dataset.state = name;
				if ( batchList ) {
					batchProgress();
				}
				message.textContent = text;
				progress.hidden = ! [ 'uploading', 'processing' ].includes( name );
				button.hidden = name === 'uploaded';
				button.textContent = [ 'uncertain', 'cancelled' ].includes( name ) ? 'Check & Retry' :
					( name === 'failed' ? 'Retry' : 'Cancel' );
			}
			if ( ! file.size || file.size > bytes ) {
				state( 'failed', file.size ? 'Exceeds upload limit' : 'Empty file' );
				button.hidden = true;
				return;
			}
			if ( names.has( file.name.toLowerCase() ) ) {
				warning.textContent = 'Repeated filename';
			}
			names.add( file.name.toLowerCase() );
			const operation = Array.from( crypto.getRandomValues( new Uint8Array( 8 ) ),
				function ( byte ) { return byte.toString( 16 ).padStart( 2, '0' ); } ).join( '' );
			const item = { form, file, operation, progress, row, warning, state, prepared };
			if ( match ) {
				// Freeze the reviewed slot for this operation, including retries.
				item.expectedFinal = match.cells[ 1 ].dataset.assetId;
			}
			if ( batchList ) {
				pending.push( item );
			} else {
				ready.push( item );
				submit.disabled = false;
			}
			state( 'queued', 'Queued' );
			button.onclick = function () {
				if ( item.xhr ) {
					item.xhr.abort();
				} else if ( row.dataset.state === 'queued' ) {
					const queue = ready.includes( item ) ? ready : pending;
					queue.splice( queue.indexOf( item ), 1 );
					state( 'cancelled', 'Cancelled' );
					submit.disabled = ! ready.length;
				} else if ( item.file ) {
					state( 'queued', 'Queued' );
					pending.push( item );
					next();
				}
			};
		}

		function choose( files ) {
			if ( ! input.multiple && ( files.length > 1 || ready.length ) ) {
				hint.textContent = 'Choose one final per proof. Cancel any queued choice first. ' + limits;
				return;
			}
			Array.from( files ).forEach( ( file ) => add( file ) );
			input.value = '';
		}
		input.onchange = function () { choose( input.files ); };
		bindDrop( form, choose );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			pending.push( ...ready.splice( 0 ) );
			submit.disabled = true;
			next();
		} );
	} );

	// Match only approved rows rendered by the server. Names suggest a pairing,
	// never authority. The chosen row supplies the proof ID and scoped nonce.
	if ( ! panel || ! finals.size ) {
		return;
	}
	const picker = panel.querySelector( 'input[type=file]' );
	const prepared = panel.querySelector( '[name=workstation_prepared]' );
	const review = panel.querySelector( '.ap-review' );
	const results = panel.querySelector( '.ap-batch-progress' );
	const start = panel.querySelector( '.ap-batch-footer button' );
	const summary = panel.querySelector( '[role=status]' );
	const choices = document.createElement( 'select' );
	const entries = new Set();
	const byName = new Map();
	const first = finals.values().next().value;
	const maxBytes = Number( first.form.dataset.maxBytes );

	function batchProgress() {
		const total = results.children.length;
		const uploaded = results.querySelectorAll( '[data-state=uploaded]' ).length;
		const attention = results.querySelectorAll( '[data-state=failed], [data-state=uncertain], [data-state=cancelled]' ).length;
		const progress = panel.querySelector( '.ap-batch-status' );
		const report = uploaded + ' of ' + total + ' uploaded' +
			( attention ? ' · ' + attention + ( attention === 1 ? ' needs attention' : ' need attention' ) : '' );
		if ( progress.textContent !== report ) {
			progress.textContent = report;
		}
	}

	function stem( name ) {
		const dot = name.lastIndexOf( '.' );
		return ( dot > 0 ? name.slice( 0, dot ) : name ).normalize( 'NFC' ).toLowerCase();
	}

	choices.add( new Option( 'Choose approved proof…', '' ) );
	finals.forEach( function ( proof, id ) {
		const key = stem( proof.name );
		// A duplicate stem remains ambiguous even if one proof already has a final.
		byName.set( key, byName.has( key ) ? null : id );
		choices.add( new Option( proof.label, id ) );
	} );

	function reviewMatches() {
		const counts = new Map();
		for ( const entry of entries ) {
			const id = entry.select.value;
			counts.set( id, ( counts.get( id ) || 0 ) + 1 );
		}
		let ready = 0;
		for ( const entry of entries ) {
			const id = entry.select.value;
			const proof = finals.get( id );
			entry.ready = false;
			if ( ! proof ) {
				entry.note.textContent = entry.reason;
			} else if ( counts.get( id ) > 1 ) {
				entry.note.textContent = 'Multiple files for this proof. Reassign or skip one.';
			} else {
				entry.ready = true;
				ready++;
				entry.note.textContent = proof.cell.dataset.assetId === '0' ? 'Ready' : 'Replaces ' + proof.cell.textContent.trim();
			}
			entry.row.dataset.state = entry.ready ? 'ready' : 'review';
		}
		start.disabled = ! ready || active || pending.length > 0;
		summary.textContent = entries.size ? ready + ' ready · ' + ( entries.size - ready ) + ( entries.size - ready === 1 ? ' needs review' : ' need review' ) : '';
	}

	function chooseFinals( files ) {
		for ( const file of files ) {
			const row = element( 'li', '' );
			const note = element( 'span', 'ap-result' );
			const skip = element( 'button', 'button button-small', 'Skip' );
			skip.type = 'button';
			skip.setAttribute( 'aria-label', 'Skip ' + file.name );
			const select = choices.cloneNode( true );
			select.setAttribute( 'aria-label', 'Proof for ' + file.name );
			const entry = { file, row, note, select, prepared: prepared.checked, reason: 'No matching filename' };
			const id = byName.get( stem( file.name ) );
			if ( ! file.size || file.size > maxBytes ) {
				select.disabled = true;
				entry.reason = file.size ? 'Exceeds upload limit' : 'Empty file';
			} else if ( id === null ) {
				entry.reason = 'Several proofs share this name';
			} else if ( id ) {
				if ( finals.get( id ).cell.dataset.assetId === '0' ) {
					select.value = id;
				} else {
					entry.reason = 'Already matched. Select the proof to replace its final.';
				}
			}
			select.onchange = reviewMatches;
			skip.onclick = function () {
				row.remove();
				entries.delete( entry );
				reviewMatches();
			};
			row.append( element( 'strong', '', file.name ), select, note, skip );
			review.append( row );
			entries.add( entry );
		}
		picker.value = '';
		reviewMatches();
	}

	start.onclick = function () {
		const batch = Array.from( entries ).filter( ( entry ) => entry.ready );
		const replacements = batch.filter( ( entry ) => finals.get( entry.select.value ).cell.dataset.assetId !== '0' );
		if ( replacements.length && ! window.confirm( replacements.length === 1 ?
			'Replace the existing final for ' + finals.get( replacements[ 0 ].select.value ).label + '?' :
			'Replace existing finals for ' + replacements.length + ' approved proofs?' ) ) {
			return;
		}
		for ( const entry of batch ) {
			finals.get( entry.select.value ).add( entry.file, results, entry.prepared );
			entry.row.remove();
			entries.delete( entry );
		}
		reviewMatches();
		next();
	};

	panel.querySelector( '.ap-batch-limits' ).textContent = first.limits;
	picker.onchange = function () { chooseFinals( picker.files ); };
	bindDrop( panel, chooseFinals );
	panel.hidden = false;
} )();

( function () {
	'use strict';

	const filters = document.querySelector( '.ap-filters' );
	if ( ! filters ) {
		return;
	}
	const bulk = document.querySelector( '#ap-remove-bulk' );
	const select = document.querySelector( '.ap-select-visible' );
	const matches = {
		all: () => true,
		selected: ( card ) => card.dataset.selected === '1',
		unselected: ( card ) => card.dataset.selected === '0',
		commented: ( card ) => card.dataset.commented === '1',
		missing: ( card ) => card.dataset.hasFinal === '0'
	};
	let filter = 'all';

	function available() {
		return Array.from( document.querySelectorAll( '.ap-proof-card:not([hidden]) .ap-proof-actions input' ) );
	}

	function selection() {
		if ( ! bulk ) {
			return;
		}
		const boxes = available();
		const count = boxes.filter( ( box ) => box.checked ).length;
		select.disabled = ! boxes.length;
		select.checked = count > 0 && count === boxes.length;
		select.indeterminate = count > 0 && count < boxes.length;
		bulk.querySelector( 'button' ).disabled = ! count || count > 50;
		bulk.querySelector( '[role=status]' ).textContent = count + ' checked' + ( count > 50 ? ' · Choose up to 50' : '' );
	}

	function refresh() {
		const cards = document.querySelectorAll( '.ap-proof-card' );
		let count = 0;
		cards.forEach( function ( card ) {
			card.hidden = ! matches[ filter ]( card );
			const box = card.querySelector( 'input' );
			if ( card.hidden && box ) {
				box.checked = false;
			}
			if ( ! card.hidden ) {
				count++;
			}
		} );
		filters.querySelector( '[role=status]' ).textContent = count + ' of ' + cards.length + ' shown';
		selection();
	}

	filters.hidden = false;
	filters.addEventListener( 'click', function ( event ) {
		if ( event.target.dataset.filter ) {
			filter = event.target.dataset.filter;
			filters.querySelectorAll( 'button' ).forEach( function ( button ) {
				button.setAttribute( 'aria-pressed', String( button.dataset.filter === filter ) );
			} );
			refresh();
		}
	} );
	if ( bulk ) {
		select.parentElement.hidden = false;
		select.onchange = function () {
			available().forEach( function ( box, index ) {
				box.checked = select.checked && index < 50;
			} );
			selection();
		};
		document.addEventListener( 'change', function ( event ) {
			if ( event.target.matches( '.ap-proof-actions input' ) ) {
				selection();
			}
		} );
		document.querySelectorAll( '.ap-removal' ).forEach( function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				if ( document.querySelector( '.ap-queue [data-state="queued"], .ap-queue [data-state="uploading"], .ap-queue [data-state="processing"]' ) ) {
					event.preventDefault();
					bulk.querySelector( '[role=status]' ).textContent = 'Finish or cancel uploads before removing proofs.';
					return;
				}
				const count = form === bulk ? available().filter( ( box ) => box.checked ).length : 1;
				if ( ! count || ! window.confirm( 'Permanently remove ' + count + ( count === 1 ? ' proof and its original?' : ' proofs and their originals?' ) ) ) {
					event.preventDefault();
				}
			} );
		} );
	}
	document.addEventListener( 'aperture-proof-added', refresh );
	refresh();
} )();
