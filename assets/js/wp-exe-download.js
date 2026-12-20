/**
 * Public frontend download orchestrator for eXeLearning embeds.
 *
 * Wires up the split-button rendered by ExeLearning_Download_Button_Renderer:
 *
 *   - `.elpx` items download the raw attachment URL directly.
 *   - Any other format triggers a client-side export by lazy-loading the
 *     static editor in a hidden iframe (served by ExeLearning_Export_Bootstrap)
 *     and asking it via postMessage to run `SharedExporters.quickExport()`.
 *
 * The editor iframe is reused across downloads within the same page and is
 * disposed of after a short idle period.
 *
 * @package Exelearning
 */
( function() {
	'use strict';

	var CONFIG = window.wpExeDownloadConfig || {};
	var EDITOR_BASE = CONFIG.editorUrl || '';
	var I18N = CONFIG.i18n || {};

	var worker = null;
	var nextRequestId = 1;
	var busyCounts = new WeakMap();

	function l10n( key, fallback ) {
		return ( I18N[ key ] && String( I18N[ key ] ) ) || fallback;
	}

	function exportBootstrapUrl( attachmentId ) {
		// We never embed this URL in markup directly; build it on demand.
		// Build on the WordPress home URL (exportBase) so subdirectory installs
		// (e.g. /wp) resolve correctly; fall back to the origin root if absent.
		var base = CONFIG.exportBase || ( window.location.origin + '/' );
		var u = new URL( base, window.location.href );
		u.searchParams.set( 'exe_export', '1' );
		u.searchParams.set( 'attachment_id', String( attachmentId ) );
		return u.toString();
	}

	// Every listener, timer and pending request belongs to exactly one attachment.
	function ensureIframe( attachmentId ) {
		if ( worker && worker.id === attachmentId ) {
			clearTimeout( worker.idle );
			return worker;
		}
		if ( worker ) {
			worker.dispose( new Error( 'Attachment changed' ) );
		}

		var frame = document.createElement( 'iframe' );
		var url = exportBootstrapUrl( attachmentId );
		var origin = new URL( url ).origin;
		var requests = new Map();
		var state = { id: attachmentId, dispose: dispose, request: request, active: 0 };
		worker = state;
		var resolveReady, rejectReady;
		state.ready = new Promise( function( resolve, reject ) {
			resolveReady = resolve;
			rejectReady = reject;
		} );

		function dispose( error ) {
			if ( worker !== state ) {
				return;
			}
			worker = null;
			clearTimeout( timeout );
			clearTimeout( state.idle );
			window.removeEventListener( 'message', receive );
			frame.removeEventListener( 'error', failed );
			frame.remove();
			rejectReady( error );
			requests.forEach( function( pending ) {
				clearTimeout( pending.timer );
				pending.reject( error );
			} );
			requests.clear();
		}

		function failed() {
			dispose( new Error( 'iframe failed to load' ) );
		}

		function receive( event ) {
			if ( worker !== state || event.source !== frame.contentWindow || event.origin !== origin ) {
				return;
			}
			var data = event.data || {};
			if ( data.type === 'DOCUMENT_LOAD_ERROR' || ( data.type === 'DOCUMENT_LOADED' && data.projectImported !== true ) ) {
				dispose( new Error( 'Project import failed' ) );
				return;
			}
			if ( data.type === 'DOCUMENT_LOADED' ) {
				clearTimeout( timeout );
				frame.removeEventListener( 'error', failed );
				resolveReady();
				return;
			}
			var pending = requests.get( data.requestId );
			if ( ! pending || ( data.type !== 'EXPORT_FILE' && data.type !== 'REQUEST_EXPORT_ERROR' ) ) {
				return;
			}
			requests.delete( data.requestId );
			clearTimeout( pending.timer );
			if ( data.type === 'REQUEST_EXPORT_ERROR' || data.error ) {
				pending.reject( new Error( data.error || 'Export failed' ) );
			} else if ( ( data.bytes instanceof ArrayBuffer || ArrayBuffer.isView( data.bytes ) ) && data.bytes.byteLength ) {
				pending.resolve( data );
			} else {
				pending.reject( new Error( 'Invalid export bytes' ) );
			}
		}

		function request( format ) {
			return new Promise( function( resolve, reject ) {
				if ( worker !== state || ! frame.contentWindow ) {
					throw new Error( 'Editor iframe not ready' );
				}
				var requestId = 'exe-' + ( nextRequestId++ );
				var timer = setTimeout( function() {
					requests.delete( requestId );
					reject( new Error( 'Export timed out' ) );
				}, 120000 );
				requests.set( requestId, { resolve: resolve, reject: reject, timer: timer } );
				try {
					frame.contentWindow.postMessage(
						{ type: 'REQUEST_EXPORT', requestId: requestId, data: { format: format } },
						origin
					);
				} catch ( error ) {
					requests.delete( requestId );
					clearTimeout( timer );
					reject( error );
				}
			} );
		}

		var timeout = setTimeout( function() {
			dispose( new Error( 'export iframe timeout' ) );
		}, 120000 );
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.setAttribute( 'title', 'eXeLearning export worker' );
		frame.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:1px;height:1px;border:0;visibility:hidden;';
		frame.src = url;
		window.addEventListener( 'message', receive );
		frame.addEventListener( 'error', failed );
		document.body.appendChild( frame );
		return state;
	}

	function triggerDownload( blob, filename ) {
		var url = URL.createObjectURL( blob );
		var link = document.createElement( 'a' );
		link.href = url;
		link.download = filename;
		document.body.appendChild( link );
		link.click();
		document.body.removeChild( link );
		setTimeout( function() {
			URL.revokeObjectURL( url );
		}, 1000 );
	}

	function linkDownload( url, filename ) {
		var link = document.createElement( 'a' );
		link.href = url;
		link.download = filename;
		document.body.appendChild( link );
		link.click();
		document.body.removeChild( link );
	}

	function setBusy( container, busy ) {
		if ( ! container ) {
			return;
		}
		var count = ( busyCounts.get( container ) || 0 ) + ( busy ? 1 : -1 );
		busyCounts.set( container, count );
		if ( count > 0 ) {
			container.setAttribute( 'data-busy', '1' );
		} else {
			container.removeAttribute( 'data-busy' );
		}
	}

	function showFailure( container ) {
		var previous = container.querySelector( '.exelearning-download__status' );
		if ( previous ) {
			previous.remove();
		}
		// Each timeout only removes the message that scheduled it.
		var status = document.createElement( 'span' );
		status.className = 'exelearning-download__status';
		status.setAttribute( 'role', 'status' );
		status.textContent = l10n( 'failed', 'Download failed. Please try again.' );
		container.appendChild( status );
		setTimeout( function() { status.remove(); }, 4000 );
	}

	function closeAllMenus() {
		var open = document.querySelectorAll( '.exelearning-download__menu[data-open="1"]' );
		open.forEach( function( menu ) {
			menu.hidden = true;
			menu.removeAttribute( 'data-open' );
			var toggle = menu.parentNode && menu.parentNode.querySelector( '.exelearning-download__toggle' );
			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', 'false' );
			}
		} );
	}

	/**
	 * Download a single format. Shared by the frontend delegated click handler
	 * and the Gutenberg edit-mode toolbar (window.wpExeDownload.downloadFormat).
	 *
	 * `.elpx` downloads the raw attachment directly; any other format runs a
	 * client-side export inside the hidden editor iframe.
	 *
	 * @param {Object}      params               Download parameters.
	 * @param {string}      params.format        Format id (e.g. 'elpx', 'scorm12').
	 * @param {string}      [params.suffix]      Filename suffix (e.g. '_scorm.zip').
	 * @param {number}      params.attachmentId  Attachment post ID.
	 * @param {string}      [params.elpUrl]      Raw attachment URL (for '.elpx').
	 * @param {string}      [params.slug]        Filename base.
	 * @param {Element}     [params.container]   Element used for busy/status UI.
	 * @return {Promise} Resolves when the download is triggered.
	 */
	function downloadFormat( params ) {
		params = params || {};
		var format = params.format;
		var suffix = params.suffix || '';
		var attachmentId = params.attachmentId;
		var elpUrl = params.elpUrl;
		var slug = params.slug || ( 'project-' + attachmentId );
		var container = params.container || null;

		if ( format === 'elpx' ) {
			// The .elpx is the uploaded attachment itself — no editor/export
			// needed. Prefer fetch + blob over a plain `<a download>` because a
			// download navigation can bypass the environment that serves the
			// upload (e.g. WordPress Playground serves uploads from a service
			// worker that a top-level download request never reaches, yielding
			// "the file isn't available on the site"). A page fetch goes through
			// that worker, so the blob download works everywhere; fall back to a
			// direct link if fetch is unavailable or fails.
			var elpxName = slug + suffix;
			if ( ! elpUrl ) {
				return Promise.reject( new Error( 'Missing .elpx URL' ) );
			}
			if ( typeof window.fetch !== 'function' ) {
				linkDownload( elpUrl, elpxName );
				return Promise.resolve();
			}
			setBusy( container, true );
			return window.fetch( elpUrl, { credentials: 'same-origin' } )
				.then( function( resp ) {
					if ( ! resp.ok ) {
						throw new Error( 'HTTP ' + resp.status );
					}
					return resp.blob();
				} )
				.then( function( blob ) {
					triggerDownload( blob, elpxName );
				} )
				.catch( function() {
					// Last resort: let the browser try the direct attachment URL.
					linkDownload( elpUrl, elpxName );
				} )
				.finally( function() {
					setBusy( container, false );
				} );
		}

		if ( ! attachmentId || ! EDITOR_BASE ) {
			console.error( '[wp-exe-download] Missing attachment id or editor URL' );
			return Promise.reject( new Error( 'Missing attachment id or editor URL' ) );
		}

		setBusy( container, true );

		var state = ensureIframe( attachmentId );
		state.active++;
		return state.ready
			.then( function() {
				return state.request( format );
			} )
			.then( function( result ) {
				var mime = result.mimeType;
				if ( ! mime || mime === 'application/octet-stream' ) {
					mime = format === 'epub3' ? 'application/epub+zip' : 'application/zip';
				}
				var blob = new Blob( [ result.bytes ], { type: mime } );
				triggerDownload( blob, slug + suffix );
			} )
			.catch( function( err ) {
				console.error( '[wp-exe-download]', err );
				if ( container ) {
					showFailure( container );
				}
				throw err;
			} )
			.finally( function() {
				setBusy( container, false );
				state.active--;
				if ( worker === state && ! state.active ) {
					state.idle = setTimeout( function() {
						if ( ! state.active ) {
							state.dispose();
						}
					}, 60000 );
				}
			} );
	}

	function onClick( event ) {
		var target = event.target.closest( '[data-format]' );
		var toggle = event.target.closest( '.exelearning-download__toggle' );
		var container = event.target.closest( '.exelearning-download' );

		if ( toggle && container ) {
			event.preventDefault();
			var menu = container.querySelector( '.exelearning-download__menu' );
			if ( ! menu ) {
				return;
			}
			var isOpen = menu.getAttribute( 'data-open' ) === '1';
			closeAllMenus();
			if ( ! isOpen ) {
				menu.hidden = false;
				menu.setAttribute( 'data-open', '1' );
				toggle.setAttribute( 'aria-expanded', 'true' );
			}
			return;
		}

		if ( ! target || ! container ) {
			closeAllMenus();
			return;
		}

		if ( target.disabled || target.classList.contains( 'exelearning-download__item--disabled' ) ) {
			event.preventDefault();
			return;
		}
		var format = target.getAttribute( 'data-format' );
		var suffix = target.getAttribute( 'data-suffix' ) || '';
		var attachmentId = parseInt( container.getAttribute( 'data-attachment-id' ), 10 );
		var elpUrl = container.getAttribute( 'data-elp-url' );
		var slug = container.getAttribute( 'data-slug' ) || ( 'project-' + attachmentId );
		closeAllMenus();
		event.preventDefault();

		downloadFormat( {
			format: format,
			suffix: suffix,
			attachmentId: attachmentId,
			elpUrl: elpUrl,
			slug: slug,
			container: container,
		} ).catch( function() { /* downloadFormat already reported the error. */ } );
	}

	/**
	 * Point the package's own "Download .elpx" button at the original upload.
	 *
	 * The download-source-file iDevice's inline onclick calls the package's
	 * global downloadElpx(), which refetches every file of the package and
	 * rebuilds the ZIP in the browser. Inside the embed that never saves a file:
	 * the content CSP blocks the blob: workers fflate compresses in, and the
	 * sandbox drops downloads (exelearning/exelearning#2488). Packages exported
	 * before exelearning/exelearning#2196 also rebuild without content.xml. The
	 * toolbar already offers the original .elpx, so serve that instead.
	 *
	 * Only while this embed's toolbar offers an enabled .elpx item, and only
	 * while the frame is same-origin: with a cross-origin content origin the
	 * access throws and the package keeps its own download.
	 *
	 * @param {Element} frame Element whose load event fired.
	 */
	function routeContentDownload( frame ) {
		if ( ! frame || frame.tagName !== 'IFRAME' || ! frame.classList.contains( 'exelearning-iframe' ) ) {
			return;
		}
		var embed = frame.closest( '.exelearning-preview, .exelearning-block-frontend' );
		var container = embed && embed.querySelector( '.exelearning-download[data-elp-url]' );
		var item = container && container.querySelector( '[data-format="elpx"]:not(.exelearning-download__item--disabled)' );
		if ( ! item ) {
			return;
		}
		var params = {
			format: 'elpx',
			suffix: item.getAttribute( 'data-suffix' ) || '.elpx',
			attachmentId: parseInt( container.getAttribute( 'data-attachment-id' ), 10 ),
			elpUrl: container.getAttribute( 'data-elp-url' ),
			slug: container.getAttribute( 'data-slug' ),
			container: container,
		};
		try {
			var win = frame.contentWindow;
			if ( ! win || typeof win.downloadElpx !== 'function' ) {
				return;
			}
			win.downloadElpx = function() {
				return downloadFormat( params );
			};
		} catch ( e ) {
			// Cross-origin frame: leave the package's own download in place.
		}
	}

	// `load` does not bubble, but it is dispatched through the capture phase, so
	// one listener sees every embed iframe, including later in-frame navigations.
	document.addEventListener( 'load', function( event ) {
		routeContentDownload( event.target );
	}, true );

	// Public API so the block editor can reuse the exact same export pipeline.
	window.wpExeDownload = {
		downloadFormat: downloadFormat,
	};

	function init() {
		// Frames that finished loading before this script ran.
		Array.prototype.forEach.call( document.querySelectorAll( 'iframe.exelearning-iframe' ), routeContentDownload );
		document.addEventListener( 'click', onClick );
		document.addEventListener( 'keydown', function( e ) {
			if ( e.key === 'Escape' ) {
				closeAllMenus();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
