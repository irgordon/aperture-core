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
	const links = Array.from( document.querySelectorAll( 'a.ap-preview' ) );
	if ( ! viewer || ! links.length || typeof viewer.showModal !== 'function' ) {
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

	links.forEach( function ( link, index ) {
		link.setAttribute( 'aria-haspopup', 'dialog' );
		link.addEventListener( 'click', function ( event ) {
			if ( event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) {
				return;
			}
			event.preventDefault();
			viewer.hidden = false;
			viewer.showModal();
			show( index );
		} );
	} );

	viewer.querySelectorAll( '[data-step]' ).forEach( function ( button ) {
		button.hidden = links.length === 1;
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
