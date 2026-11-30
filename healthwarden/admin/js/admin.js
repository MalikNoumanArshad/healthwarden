/**
 * HealthWarden admin UI.
 *
 * Progressive enhancement: every action also works as a plain form without
 * JavaScript. With JavaScript, scans are driven from the browser (one short
 * batch per request), so they progress even when WP-Cron does not run.
 */
( function () {
	'use strict';

	var config = window.healthWardenAdmin || { i18n: {}, restPath: '/healthwarden/v1' };
	var i18n = config.i18n;
	var apiFetch = window.wp && window.wp.apiFetch;

	function api( path, method, data ) {
		return apiFetch( {
			path: config.restPath + path,
			method: method || 'GET',
			data: data
		} );
	}

	function format( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return template.replace( /%(\d+)\$d/g, function ( match, index ) {
			return String( args[ parseInt( index, 10 ) - 1 ] );
		} );
	}

	function liveNotice( message, type ) {
		var region = document.getElementById( 'sp-live-notices' );
		if ( ! region ) {
			return;
		}
		var notice = document.createElement( 'div' );
		notice.className = 'notice notice-' + ( type || 'info' ) + ' inline';
		var p = document.createElement( 'p' );
		p.textContent = message;
		notice.appendChild( p );
		region.innerHTML = '';
		region.appendChild( notice );
	}

	/* ------------------------------------------------------------------
	 * Confirmation dialog (native <dialog>, falls back to window.confirm).
	 * ---------------------------------------------------------------- */
	function confirmAction( message ) {
		var dialog = document.getElementById( 'sp-confirm-dialog' );
		if ( ! dialog || typeof dialog.showModal !== 'function' ) {
			return Promise.resolve( window.confirm( message ) ); // eslint-disable-line no-alert
		}
		dialog.querySelector( '.sp-dialog-message' ).textContent = message;
		return new Promise( function ( resolve ) {
			dialog.addEventListener( 'close', function onClose() {
				dialog.removeEventListener( 'close', onClose );
				resolve( dialog.returnValue === 'confirm' );
			} );
			dialog.returnValue = '';
			dialog.showModal();
			dialog.querySelector( '.sp-dialog-confirm' ).focus();
		} );
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form.matches || ! form.matches( '[data-sp-confirm]' ) || form.dataset.spConfirmed ) {
			return;
		}
		event.preventDefault();
		confirmAction( form.getAttribute( 'data-sp-confirm' ) ).then( function ( ok ) {
			if ( ok ) {
				form.dataset.spConfirmed = '1';
				form.submit();
			}
		} );
	} );

	/* ------------------------------------------------------------------
	 * Scan panel: start, drive batches, progress, cancel.
	 * ---------------------------------------------------------------- */
	var panel = document.querySelector( '.sp-scan-panel' );
	var driving = false;

	function showRunning( running ) {
		if ( ! panel ) {
			return;
		}
		panel.querySelector( '.sp-scan-idle' ).hidden = running;
		panel.querySelector( '.sp-scan-running' ).hidden = ! running;
	}

	function renderProgress( scan ) {
		if ( ! panel || ! scan ) {
			return;
		}
		var bar = panel.querySelector( '.sp-progress-bar' );
		var wrap = panel.querySelector( '.sp-progress' );
		var text = panel.querySelector( '.sp-progress-text' );
		bar.style.width = scan.percent + '%';
		wrap.setAttribute( 'aria-valuenow', String( scan.percent ) );
		var label = scan.percent + '% · ' + format( i18n.progress, scan.done, scan.total );
		if ( scan.phase ) {
			label += ' · ' + scan.phase;
		}
		text.textContent = label;
	}

	function finish( state ) {
		driving = false;
		if ( state === 'completed' ) {
			liveNotice( i18n.completed, 'success' );
			window.setTimeout( function () {
				window.location.reload();
			}, 800 );
			return;
		}
		if ( state === 'cancelled' ) {
			liveNotice( i18n.cancelled, 'info' );
		} else if ( state === 'failed' ) {
			liveNotice( i18n.failed, 'error' );
		}
		window.setTimeout( function () {
			window.location.reload();
		}, 1200 );
	}

	function drive() {
		if ( driving ) {
			return;
		}
		driving = true;
		showRunning( true );

		var step = function () {
			api( '/scans/process', 'POST' ).then( function ( result ) {
				if ( result.scan ) {
					renderProgress( result.scan );
				}
				var status = result.scan ? result.scan.status : 'idle';
				if ( result.state === 'completed' || ( status !== 'running' && result.state !== 'busy' ) ) {
					finish( result.state === 'completed' ? 'completed' : status );
					return;
				}
				// "busy" means WP-Cron or another tab is processing: poll more gently.
				window.setTimeout( step, result.state === 'busy' ? 4000 : 400 );
			} ).catch( function () {
				liveNotice( i18n.stalled, 'warning' );
				window.setTimeout( step, 8000 );
			} );
		};
		step();
	}

	if ( panel ) {
		var startForm = panel.querySelector( '.sp-start-form' );
		var cancelForm = panel.querySelector( '.sp-cancel-form' );

		if ( startForm && apiFetch ) {
			startForm.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				var modules = Array.prototype.map.call( startForm.querySelectorAll( 'input[name="modules[]"]:checked' ), function ( input ) {
					return input.value;
				} );
				var button = startForm.querySelector( '.sp-start-scan' );
				button.disabled = true;
				liveNotice( i18n.starting, 'info' );
				api( '/scans', 'POST', { modules: modules } ).then( function ( result ) {
					panel.setAttribute( 'data-active-scan', String( result.scan.id ) );
					renderProgress( result.scan );
					document.getElementById( 'sp-live-notices' ).innerHTML = '';
					drive();
				} ).catch( function ( error ) {
					button.disabled = false;
					liveNotice( ( error && error.message ) || i18n.error, 'error' );
				} );
			} );
		}

		if ( cancelForm && apiFetch ) {
			cancelForm.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				confirmAction( i18n.cancelScan ).then( function ( ok ) {
					if ( ! ok ) {
						return;
					}
					var id = panel.getAttribute( 'data-active-scan' );
					api( '/scans/' + encodeURIComponent( id ) + '/cancel', 'POST' ).then( function () {
						finish( 'cancelled' );
					} ).catch( function ( error ) {
						liveNotice( ( error && error.message ) || i18n.error, 'error' );
					} );
				} );
			} );
		}

		if ( panel.getAttribute( 'data-active-scan' ) && apiFetch ) {
			drive();
		}
	}

	/* ------------------------------------------------------------------
	 * Recheck buttons (list rows and detail page).
	 * ---------------------------------------------------------------- */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest && event.target.closest( '.sp-recheck' );
		if ( ! button || ! apiFetch ) {
			return;
		}
		event.preventDefault();
		var id = button.getAttribute( 'data-issue' );
		var container = button.closest( 'td, form' );
		var output = container ? container.querySelector( '.sp-recheck-result' ) : null;
		button.disabled = true;
		if ( output ) {
			output.textContent = i18n.rechecking;
		}
		api( '/issues/' + encodeURIComponent( id ) + '/recheck', 'POST' ).then( function ( result ) {
			if ( output ) {
				output.textContent = result.message;
				output.className = 'sp-recheck-result sp-recheck-' + result.result;
			}
			if ( button.getAttribute( 'data-reload' ) && result.result === 'resolved' ) {
				window.setTimeout( function () {
					window.location.reload();
				}, 1200 );
			}
		} ).catch( function ( error ) {
			if ( output ) {
				output.textContent = ( error && error.message ) || i18n.error;
				output.className = 'sp-recheck-result sp-recheck-error';
			}
		} ).finally( function () {
			button.disabled = false;
		} );
	} );

	/* ------------------------------------------------------------------
	 * Settings tabs (all sections remain in one form).
	 * ---------------------------------------------------------------- */
	var tablist = document.querySelector( '.sp-tabs' );
	if ( tablist ) {
		var tabs = Array.prototype.slice.call( tablist.querySelectorAll( '[role="tab"]' ) );
		var select = function ( tab, focus ) {
			tabs.forEach( function ( other ) {
				var selected = other === tab;
				other.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
				other.tabIndex = selected ? 0 : -1;
				document.getElementById( other.getAttribute( 'aria-controls' ) ).hidden = ! selected;
			} );
			if ( focus ) {
				tab.focus();
			}
			try {
				window.sessionStorage.setItem( 'healthwardenSettingsTab', tab.id );
			} catch ( e ) {
				// Storage unavailable: ignore.
			}
		};
		tablist.hidden = false;
		tabs.forEach( function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				select( tab, false );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var next = null;
				if ( event.key === 'ArrowRight' ) {
					next = tabs[ ( index + 1 ) % tabs.length ];
				} else if ( event.key === 'ArrowLeft' ) {
					next = tabs[ ( index - 1 + tabs.length ) % tabs.length ];
				} else if ( event.key === 'Home' ) {
					next = tabs[ 0 ];
				} else if ( event.key === 'End' ) {
					next = tabs[ tabs.length - 1 ];
				}
				if ( next ) {
					event.preventDefault();
					select( next, true );
				}
			} );
		} );
		var initial = tabs[ 0 ];
		try {
			var saved = window.sessionStorage.getItem( 'healthwardenSettingsTab' );
			if ( saved && document.getElementById( saved ) ) {
				initial = document.getElementById( saved );
			}
		} catch ( e ) {
			// Storage unavailable: ignore.
		}
		select( initial, false );

		// Show the section that contains an invalid field when saving.
		document.querySelector( '.sp-settings' ).addEventListener( 'invalid', function ( event ) {
			var section = event.target.closest( '[role="tabpanel"]' );
			if ( section && section.hidden ) {
				select( document.getElementById( section.getAttribute( 'aria-labelledby' ) ), false );
			}
		}, true );
	}

	/* ------------------------------------------------------------------
	 * Copy to clipboard.
	 * ---------------------------------------------------------------- */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest && event.target.closest( '.sp-copy' );
		if ( ! button ) {
			return;
		}
		var target = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! target ) {
			return;
		}
		var done = function () {
			liveNotice( i18n.copied, 'success' );
		};
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( target.value ).then( done );
		} else {
			target.select();
			document.execCommand( 'copy' );
			done();
		}
	} );
}() );
