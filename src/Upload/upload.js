/* Private JPEG transfers. IndexedDB stores the plan, never file bytes or credentials. */
( () => {
	'use strict';

	const hex = ( bytes ) => Array.from( new Uint8Array( bytes ), ( n ) => n.toString( 16 ).padStart( 2, '0' ) ).join( '' );
	const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

	function store( key, value ) {
		return new Promise( ( resolve, reject ) => {
			const open = indexedDB.open( 'aperture-transfers', 1 );
			open.onupgradeneeded = () => open.result.createObjectStore( 'plans' );
			open.onerror = reject;
			open.onsuccess = () => {
				const db = open.result;
				const transaction = db.transaction( 'plans', 'readwrite' );
				const plans = transaction.objectStore( 'plans' );
				const cursor = plans.openKeyCursor();
				cursor.onsuccess = () => {
					const entry = cursor.result;
					if ( entry ) {
						if ( entry.key[ 0 ] === key[ 0 ] && entry.key[ 1 ] !== key[ 1 ] ) {
							plans.delete( entry.key );
						}
						entry.continue();
					}
				};
				const operation = value === undefined ? plans.get( key ) :
					( value === null ? plans.delete( key ) : plans.put( value, key ) );
				transaction.onabort = reject;
				transaction.oncomplete = () => resolve( operation.result );
				db.close();
			};
		} );
	}

	for ( const panel of document.querySelectorAll( '.aperture-upload' ) ) {
		const d = panel.dataset;
		const key = [ d.base, d.actor, d.project ];
		const fileInput = panel.querySelector( 'input' );
		const progress = panel.querySelector( 'progress' );
		const message = panel.querySelector( '[role=status]' );
		const pause = panel.querySelector( '[data-pause]' );
		let active = false;
		let paused = false;

		function showTransfer( ref, label ) {
			let row = panel.querySelector( '[data-ref="' + ref + '"]' );
			if ( ! row ) {
				row = panel.querySelector( 'template' ).content.firstElementChild.cloneNode( true );
				row.dataset.ref = ref;
				panel.append( row );
			}
			if ( label ) {
				const cancel = row.querySelector( '[data-cancel]' );
				const result = document.createElement( 'span' );
				result.setAttribute( 'aria-live', 'polite' );
				row.replaceChildren( label + ' ', result );
				if ( cancel ) {
					row.append( ' ', cancel );
				}
			}
			return row;
		}

		async function send( path, method = 'GET', payload ) {
			const headers = { 'X-WP-Nonce': d.nonce };
			let body;
			if ( payload instanceof Blob ) {
				headers[ 'Content-Type' ] = 'application/octet-stream';
				body = payload;
			} else if ( payload ) {
				headers[ 'Content-Type' ] = 'application/json';
				body = JSON.stringify( payload );
			}
			let response;
			try {
				response = await fetch( d.base + path, {
					method, headers, body, cache: 'no-store', credentials: 'same-origin',
					redirect: 'error', mode: 'same-origin', signal: AbortSignal.timeout( 60000 ),
				} );
			} catch {
				throw { retry: true };
			}
			const data = await response.json();
			if ( ! response.ok ) {
				const delay = response.headers.get( 'Retry-After' );
				throw {
					retry: data.code === 'busy' || [ 429, 502, 504 ].includes( response.status ),
					wait: Number( delay ) * 1000 || Date.parse( delay ) - Date.now() || 0,
					code: data.code,
				};
			}
			return data;
		}

		// Poll briefly. A reload also shows the persisted decision on a quiet site.
		async function watch( row ) {
			for ( let i = 0; i < 15; i++ ) {
				await sleep( 4000 + i * 1000 );
				if ( ! row.isConnected || document.hidden ) {
					continue;
				}
				let result;
				try {
					result = await send( 'uploads/' + row.dataset.ref );
				} catch {
					return;
				}
				if ( result.state === 'validating' ) {
					continue;
				}
				if ( [ 'committed', 'rejected' ].includes( result.state ) ) {
					row.querySelector( 'span' ).textContent = d[ result.state ];
					if ( ! result.cleanup_pending ) {
						row.querySelector( '[data-cancel]' )?.remove();
					}
					if ( message.dataset.pendingUpload === row.dataset.ref ) {
						message.textContent = '';
					}
				}
				return;
			}
		}

		async function transfer( ref ) {
			const file = fileInput.files[ 0 ];
			if ( ! file || ! file.size || file.size > Number( d.limit ) || ! /\.jpe?g$/i.test( file.name ) ) {
				throw { code: 'mismatch' };
			}
			let plan = await store( key );
			if ( plan && plan.expires_at <= Date.now() / 1000 ) {
				await store( key, null );
				plan = null;
			}
			if ( ref || plan?.ref ) {
				const server = await send( 'uploads/' + ( ref || plan.ref ) );
				if ( server.project !== Number( d.project ) || server.state !== 'receiving' ) {
					await store( key, null );
					if ( [ 'validating', 'committed', 'rejected' ].includes( server.state ) ) {
						message.textContent = server.state === 'validating' ? d.pending : d[ server.state ];
						return;
					}
					throw { code: 'closed' };
				}
				plan = server;
			}
			const chunk = plan?.chunk_bytes || Number( d.chunk );
			if ( chunk > Number( d.chunk ) || Math.ceil( file.size / chunk ) > 1000 ) {
				throw { code: 'blocked' };
			}
			const digests = [];
			for ( let offset = 0; offset < file.size; offset += chunk ) {
				if ( paused ) {
					return;
				}
				const bytes = await file.slice( offset, offset + chunk ).arrayBuffer();
				digests.push( hex( await crypto.subtle.digest( 'SHA-256', bytes ) ) );
			}
			if ( plan && ( plan.total_bytes !== file.size || plan.digests?.join() !== digests.join() ) ) {
				throw { code: 'mismatch' };
			}
			plan = plan || {
				request_id: hex( crypto.getRandomValues( new Uint8Array( 16 ) ) ),
				total_bytes: file.size, chunk_bytes: chunk, digests,
			};
			await store( key, plan );
			let retries = 0;
			let warning = '';
			while ( ! paused ) {
				try {
					if ( ! plan.ref ) {
						const created = await send( 'projects/' + d.project + '/uploads', 'POST', {
							request_id: plan.request_id, display_name: file.name,
							total_bytes: file.size, chunk_bytes: chunk, digests,
						} );
						plan.ref = created.ref;
						plan.expires_at = created.expires_at;
						showTransfer( plan.ref, file.name );
						warning = created.warning ? d.warning : '';
						await store( key, plan );
					}
					const path = 'uploads/' + plan.ref;
					let state = await send( path );
					if ( [ 'committed', 'rejected' ].includes( state.state ) ) {
						await store( key, null );
						showTransfer( plan.ref, file.name ).textContent = file.name + ' ' + d[ state.state ];
						message.textContent = '';
						return;
					}
					if ( state.project !== Number( d.project ) || state.chunk_bytes !== chunk ||
						state.total_bytes !== file.size || state.digests?.join() !== digests.join() ) {
						throw { code: 'mismatch' };
					}
					progress.max = file.size;
					progress.value = state.accepted_bytes;
					while ( ! paused && state.state === 'receiving' && state.next_index < digests.length ) {
						const offset = state.next_index * chunk;
						state = await send( path + '/chunks/' + state.next_index, 'PUT', file.slice( offset, offset + chunk ) );
						progress.value = state.accepted_bytes;
						message.textContent = Math.floor( 100 * progress.position ) + '% ' + warning;
						plan.expires_at = state.expires_at;
						await store( key, plan );
						retries = 0;
					}
					if ( paused ) {
						return;
					}
					if ( state.state === 'receiving' ) {
						state = await send( path + '/complete', 'POST', { expected_step: 'seal', expected_attempts: 0 } );
					}
					if ( state.state !== 'validating' && state.state !== 'committed' ) {
						throw { code: 'closed' };
					}
					await store( key, null );
					message.textContent = ( d.pending + ' ' + warning ).trim();
					fileInput.value = '';
					message.dataset.pendingUpload = plan.ref;
					watch( showTransfer( plan.ref, file.name ) );
					return;
				} catch ( error ) {
					if ( ! error.retry || retries >= 3 || error.wait > 60000 ) {
						throw error;
					}
					await sleep( Math.max( error.wait || 0, 500 * 2 ** retries + Math.random() * 250 ) );
					retries++;
				}
			}
		}

		const pending = panel.querySelector( '[data-state="validating"]' );
		if ( pending ) {
			watch( pending );
		}

		panel.addEventListener( 'click', async ( event ) => {
			const button = event.target.closest( 'button' );
			if ( ! button ) {
				return;
			}
			if ( button === pause ) {
				paused = true;
				return;
			}
			if ( active ) {
				return;
			}
			active = true;
			paused = false;
			message.textContent = '';
			delete message.dataset.pendingUpload;
			const row = button.closest( '[data-ref]' );
			try {
				if ( button.hasAttribute( 'data-cancel' ) ) {
					if ( window.confirm( d.confirm ) ) {
						await send( 'uploads/' + row.dataset.ref, 'DELETE' );
						if ( ( await store( key ) )?.ref === row.dataset.ref ) {
							await store( key, null );
						}
						row.remove();
						message.textContent = d.cancelled;
					}
				} else {
					pause.hidden = false;
					await transfer( row?.dataset.ref );
					if ( paused ) {
						message.textContent = d.paused;
					}
				}
			} catch ( error ) {
				if ( [ 'not_found', 'expire', 'closed', 'input', 'quota' ].includes( error.code ) ) {
					await store( key, null );
				}
				message.textContent = { mismatch: d.mismatch, quota: d.quota }[ error.code ] || d.error;
			} finally {
				pause.hidden = true;
				active = false;
			}
		} );
	}
} )();
