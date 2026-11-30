/**
 * Polls → Import old polls. Filter chips, selection, and the import and
 * undo runs: 10 polls per request, one request at a time. A failed request
 * stops the run; what was done stays done and logged.
 */
( function () {
	'use strict';

	var cfg = window.tbtplImport;
	var root = document.querySelector( '.tbtpl-imp' );
	if ( ! cfg || ! root ) {
		return;
	}

	var table = root.querySelector( '.tbtpl-imp-table' );
	var notice = document.getElementById( 'tbtpl-imp-notice' );
	var countLine = root.querySelector( '.tbtpl-imp-countline' );
	var goBtn = root.querySelector( '.tbtpl-imp-go' );
	var progress = root.querySelector( '.tbtpl-imp-progress' );
	var bar = progress ? progress.querySelector( 'progress' ) : null;
	var barText = progress ? progress.querySelector( '.tbtpl-imp-progress-text' ) : null;
	var undoOk = root.querySelector( '.tbtpl-imp-undo-ok' );
	var undoBtn = root.querySelector( '.tbtpl-imp-undo-go' );
	var filter = 'all';
	var busy = false;

	function rows() {
		return table ? Array.prototype.slice.call( table.querySelectorAll( 'tbody tr[data-status]' ) ) : [];
	}

	function el( tag, text, cls ) {
		var node = document.createElement( tag );
		if ( text ) {
			node.textContent = text;
		}
		if ( cls ) {
			node.className = cls;
		}
		return node;
	}

	function plural( n, one, many ) {
		return n + ' ' + ( 1 === n ? one : many );
	}

	/* ---------- Filters and selection ---------- */

	function refresh() {
		var all = rows();
		var shown = 0;
		var selected = 0;
		var counts = { all: all.length, ready: 0, imported: 0, cant: 0 };

		all.forEach( function ( tr ) {
			var status = tr.getAttribute( 'data-status' );
			counts[ status ] = ( counts[ status ] || 0 ) + 1;
			var visible = 'all' === filter || status === filter;
			tr.hidden = ! visible;
			if ( visible ) {
				shown++;
			}
			var cb = tr.querySelector( '.tbtpl-imp-cb' );
			if ( cb && cb.checked && ! cb.disabled ) {
				selected++;
			}
		} );

		Object.keys( counts ).forEach( function ( key ) {
			var node = root.querySelector( '[data-count="' + key + '"]' );
			if ( node ) {
				node.textContent = counts[ key ];
			}
		} );
		if ( countLine ) {
			countLine.textContent = 'Showing ' + shown + ' of ' + plural( all.length, 'poll', 'polls' ) + ' · ' + selected + ' selected';
		}
		if ( goBtn ) {
			goBtn.disabled = busy || 0 === selected;
		}
		if ( undoBtn ) {
			undoBtn.disabled = busy || ! ( undoOk && undoOk.checked );
		}
	}

	root.addEventListener( 'click', function ( e ) {
		var chip = e.target.closest( '[data-filter]' );
		if ( ! chip ) {
			return;
		}
		e.preventDefault();
		filter = chip.getAttribute( 'data-filter' );
		root.querySelectorAll( '[data-filter]' ).forEach( function ( a ) {
			var on = a === chip;
			a.classList.toggle( 'current', on );
			if ( on ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		} );
		refresh();
	} );

	root.addEventListener( 'change', function ( e ) {
		if ( e.target.classList.contains( 'tbtpl-imp-all' ) ) {
			rows().forEach( function ( tr ) {
				var cb = tr.querySelector( '.tbtpl-imp-cb' );
				if ( cb && ! cb.disabled && ! tr.hidden ) {
					cb.checked = e.target.checked;
				}
			} );
		}
		refresh();
	} );

	/* ---------- Requests ---------- */

	function post( path, body ) {
		return fetch( cfg.root + path, {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: JSON.stringify( body )
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! res.ok ) {
					throw new Error( ( data && data.message ) || ( 'HTTP ' + res.status ) );
				}
				return data;
			} );
		} );
	}

	function showProgress( done, total, verb ) {
		if ( ! progress ) {
			return;
		}
		progress.hidden = false;
		bar.max = Math.max( 1, total );
		bar.value = done;
		barText.textContent = verb + ' ' + done + ' of ' + total + '…';
	}

	function setNotice( type, paragraphs, list ) {
		notice.innerHTML = '';
		var box = el( 'div', '', 'notice notice-' + type + ' inline' );
		paragraphs.forEach( function ( p ) {
			box.appendChild( el( 'p', p ) );
		} );
		if ( list && list.length ) {
			var ul = el( 'ul', '', 'tbtpl-imp-list' );
			list.forEach( function ( item ) {
				ul.appendChild( el( 'li', item ) );
			} );
			box.appendChild( ul );
		}
		var again = el( 'p' );
		var link = el( 'a', 'Rescan' );
		link.href = window.location.href;
		again.appendChild( link );
		box.appendChild( again );
		notice.appendChild( box );
		notice.scrollIntoView( { block: 'nearest' } );
	}

	function markRow( tr, result ) {
		var cell = tr.querySelector( '.tbtpl-imp-status' );
		var cb = tr.querySelector( '.tbtpl-imp-cb' );
		var select = tr.querySelector( '.tbtpl-imp-domain' );
		cell.innerHTML = '';
		if ( result.ok ) {
			tr.setAttribute( 'data-status', 'imported' );
			cb.checked = false;
			cb.disabled = true;
			select.disabled = true;
			cell.appendChild( el( 'strong', 'Imported →' ) );
			cell.appendChild( document.createTextNode( ' ' ) );
			var a = el( 'a', 'poll #' + result.poll_id );
			a.href = cfg.editBase + result.poll_id;
			cell.appendChild( a );
		} else {
			cell.appendChild( el( 'strong', 'Not imported:' ) );
			cell.appendChild( document.createTextNode( ' ' + ( result.message || '' ) ) );
		}
	}

	/* ---------- Import ---------- */

	if ( goBtn ) {
		goBtn.addEventListener( 'click', function () {
			if ( busy ) {
				return;
			}
			var picked = rows().filter( function ( tr ) {
				var cb = tr.querySelector( '.tbtpl-imp-cb' );
				return cb && cb.checked && ! cb.disabled && 'ready' === tr.getAttribute( 'data-status' );
			} );
			if ( ! picked.length ) {
				return;
			}

			var batches = [];
			for ( var i = 0; i < picked.length; i += cfg.batch ) {
				batches.push( picked.slice( i, i + cfg.batch ) );
			}

			var total = picked.length;
			var done = 0;
			var sum = { polls: 0, lessons: 0, votes: 0, skipped: 0 };
			var problems = [];

			busy = true;
			notice.innerHTML = '';
			refresh();
			showProgress( 0, total, 'Importing' );

			function finish( stopped ) {
				busy = false;
				refresh();
				var paras = [];
				var summary = 'Imported ' + plural( sum.polls, 'poll', 'polls' ) + ' into ' + plural( sum.lessons, 'lesson', 'lessons' ) +
					( 'yop' === cfg.source ? ' (' + plural( sum.votes, 'old vote', 'old votes' ) + ')' : '' ) +
					'. Purge LiteSpeed’s cache, then open two lessons to check.';
				if ( stopped ) {
					paras.push( stopped );
				}
				paras.push( summary );
				if ( 'yop' === cfg.source && ( sum.votes || sum.skipped ) ) {
					paras.push( plural( sum.votes, 'vote', 'votes' ) + ' imported, ' + sum.skipped + ' skipped (deleted users or incomplete).' );
				}
				setNotice( stopped || problems.length ? 'warning' : 'success', paras, problems );
			}

			function next( b ) {
				if ( b >= batches.length ) {
					finish( '' );
					return;
				}
				var group = batches[ b ];
				var items = group.map( function ( tr ) {
					return {
						id: parseInt( tr.getAttribute( 'data-id' ), 10 ),
						domain: tr.querySelector( '.tbtpl-imp-domain' ).value
					};
				} );

				post( 'import', { source: cfg.source, items: items } ).then( function ( data ) {
					( data.results || [] ).forEach( function ( result ) {
						var tr = table.querySelector( 'tr[data-id="' + result.id + '"]' );
						if ( tr ) {
							markRow( tr, result );
						}
						if ( result.ok ) {
							sum.polls++;
							sum.lessons += result.lessons || 0;
							sum.votes += result.votes || 0;
							sum.skipped += result.skipped || 0;
							( result.failed || [] ).forEach( function ( f ) {
								problems.push( 'Poll ' + result.id + ': “' + f.title + '” (#' + f.post_id + ') was not changed: ' + f.message );
							} );
						} else {
							problems.push( 'Poll ' + result.id + ' was not imported: ' + ( result.message || 'unknown error' ) );
						}
					} );
					done += group.length;
					showProgress( done, total, 'Importing' );
					refresh();
					next( b + 1 );
				} ).catch( function ( err ) {
					var first = items[ 0 ].id;
					var last = items[ items.length - 1 ].id;
					finish( 'Stopped at polls ' + first + '–' + last + ' (' + ( done + 1 ) + ' of ' + total + '): ' + err.message + '. What was done before stays done and logged.' );
				} );
			}

			next( 0 );
		} );
	}

	/* ---------- Undo ---------- */

	if ( undoBtn ) {
		undoOk.addEventListener( 'change', refresh );
		undoBtn.addEventListener( 'click', function () {
			if ( busy || ! undoOk.checked ) {
				return;
			}
			var total = cfg.undoTotal || 0;
			var done = 0;
			var sum = { lessons: 0, trashed: [], kept: [], missing: [] };

			busy = true;
			notice.innerHTML = '';
			refresh();
			showProgress( 0, total, 'Undoing' );

			function finish( stopped ) {
				busy = false;
				undoOk.checked = false;
				refresh();
				var paras = [];
				if ( stopped ) {
					paras.push( stopped );
				}
				paras.push( 'Undid ' + plural( done, 'poll', 'polls' ) + ': ' + plural( sum.lessons, 'lesson has', 'lessons have' ) + ' the old shortcode back. ' +
					sum.trashed.length + ' moved to the Trash.' );
				var list = [];
				sum.kept.forEach( function ( k ) {
					list.push( 'Kept poll #' + k.poll_id + ' “' + k.title + '”: ' + k.reason + '.' );
				} );
				sum.missing.forEach( function ( m ) {
					list.push( '“' + m.title + '” (#' + m.post_id + ') no longer had ' + m.new + '; left as it is.' );
				} );
				paras.push( 'Purge LiteSpeed’s cache.' );
				setNotice( stopped || sum.kept.length || sum.missing.length ? 'warning' : 'success', paras, list );
			}

			function next() {
				post( 'undo', { source: cfg.source, confirm: true } ).then( function ( data ) {
					done += data.polls || 0;
					sum.lessons += data.lessons || 0;
					sum.trashed = sum.trashed.concat( data.trashed || [] );
					sum.kept = sum.kept.concat( data.kept || [] );
					sum.missing = sum.missing.concat( data.missing || [] );
					total = Math.max( total, done + ( data.remaining || 0 ) );
					showProgress( done, total, 'Undoing' );
					if ( data.remaining > 0 && data.polls > 0 ) {
						next();
					} else {
						finish( '' );
					}
				} ).catch( function ( err ) {
					finish( 'Stopped after ' + plural( done, 'poll', 'polls' ) + ': ' + err.message + '. What was undone stays undone.' );
				} );
			}

			next();
		} );
	}

	refresh();
}() );
