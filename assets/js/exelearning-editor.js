/**
 * eXeLearning Editor Handler
 *
 * Parent-side controller for the embedded editor modal.
 * Uses EmbeddingBridge protocol only.
 */
( function( $ ) {
	'use strict';

	const FORMAT_OPTIONS = [
		{ value: 'elpx', label: 'ELPX (.elpx)' },
		{ value: 'scorm12', label: 'SCORM 1.2 (.zip)' },
		{ value: 'epub3', label: 'EPUB3 (.epub)' },
	];

	const ExeLearningEditor = {
		modal: null,
		iframe: null,
		saveBtn: null,
		formatSelect: null,
		loadingModal: null,
		currentAttachmentId: null,
		isOpen: false,
		isSaving: false,
		documentReady: false,
		hasUnsavedChanges: false,
		editorOrigin: '*',
		requestCounter: 0,
		exportRequestId: null,
		exportTimer: null,

		init: function() {
			this.modal = $( '#exelearning-editor-modal' );
			this.iframe = $( '#exelearning-editor-iframe' );
			this.saveBtn = $( '#exelearning-editor-save' );
			this.bindEvents();
		},

		insertFormatSelector: function() {
			if ( this.formatSelect ) {
				return;
			}
			const select = document.createElement( 'select' );
			select.id = 'exelearning-editor-format';
			select.className = 'regular-text';
			select.style.maxWidth = '180px';
			select.style.marginRight = '8px';

			FORMAT_OPTIONS.forEach( ( option ) => {
				const element = document.createElement( 'option' );
				element.value = option.value;
				element.textContent = option.label;
				if ( option.value === 'elpx' ) {
					element.selected = true;
				}
				select.appendChild( element );
			} );

			const closeBtn = document.getElementById( 'exelearning-editor-close' );
			if ( closeBtn && closeBtn.parentNode ) {
				closeBtn.parentNode.insertBefore( select, closeBtn );
			}
			this.formatSelect = $( select );
		},

		nextRequestId: function( prefix ) {
			this.requestCounter += 1;
			return `${ prefix }-${ Date.now() }-${ this.requestCounter }`;
		},

		getFormat: function() {
			return 'elpx';
		},

		getEditorOrigin: function() {
			try {
				return new URL( this.iframe.attr( 'src' ), window.location.href ).origin;
			} catch ( e ) {
				return '*';
			}
		},

		postToEditor: function( message ) {
			const iframeWindow = this.iframe[0]?.contentWindow;
			if ( iframeWindow ) {
				iframeWindow.postMessage( message, this.editorOrigin );
			}
		},

		bindEvents: function() {
			const self = this;

			$( '#exelearning-editor-save' ).on( 'click', function() {
				self.requestSave();
			} );

			$( '#exelearning-editor-close' ).on( 'click', function() {
				self.close();
			} );

			// Open the in-page editor modal from any trigger button that carries a
			// data-attachment-id (e.g. the attachment edit-screen meta box), instead of
			// navigating to the standalone editor page. If no modal exists on this
			// screen, the button's href is followed as a fallback.
			$( document ).on( 'click', '.exelearning-edit-page-button[data-attachment-id]', function( e ) {
				if ( ! self.modal.length || ! self.iframe.length ) {
					return;
				}
				e.preventDefault();
				self.open( $( this ).data( 'attachment-id' ) );
			} );

			window.addEventListener( 'message', function( event ) {
				self.handleMessage( event );
			} );

			$( document ).on( 'keydown', function( e ) {
				if ( e.key === 'Escape' && self.isOpen ) {
					self.close();
				}
			} );
		},

		createLoadingModal: function() {
			if ( this.loadingModal ) {
				return;
			}
			const savingText = exelearningEditorVars.i18n?.saving || 'Saving...';
			const waitText = exelearningEditorVars.i18n?.pleaseWait || 'Please wait while the file is being saved.';
			const errorCloseText = exelearningEditorVars.i18n?.close || 'Close';
			const html =
				'<div class="exelearning-loading-modal" id="exelearning-loading-modal" tabindex="-1" role="status">' +
					'<div class="exelearning-loading-modal__content">' +
						'<div class="exelearning-loading-modal__spinner"></div>' +
						'<h3 class="exelearning-loading-modal__title">' + savingText + '</h3>' +
						'<p class="exelearning-loading-modal__message">' + waitText + '</p>' +
						'<div class="exelearning-loading-modal__error">' +
							'<p class="exelearning-loading-modal__error-text"></p>' +
							'<button type="button" class="button exelearning-loading-modal__close">' + errorCloseText + '</button>' +
						'</div>' +
					'</div>' +
				'</div>';
			$( 'body' ).append( html );
			this.loadingModal = $( '#exelearning-loading-modal' );

			const self = this;
			this.loadingModal.on( 'click', '.exelearning-loading-modal__close', function() {
				self.hideLoadingModal();
			} );
		},

		showLoadingModal: function() {
			this.createLoadingModal();
			this.loadingModal.removeClass( 'is-error' ).addClass( 'is-visible' );
			this.iframe[0].blur();
			this.loadingModal[0].focus();
		},

		hideLoadingModal: function() {
			if ( this.loadingModal ) {
				this.loadingModal.removeClass( 'is-visible is-error' );
			}
		},

		saveFailedText: function() {
			return exelearningEditorVars.i18n?.saveFailed || 'Save failed';
		},

		showLoadingError: function( message ) {
			this.createLoadingModal();
			// close() during a save leaves a delayed hide that would take the message with it.
			clearTimeout( this.hideTimer );
			// is-visible too: a failed save hides the overlay first, and the
			// message would stay invisible with it.
			this.loadingModal.addClass( 'is-error is-visible' );
			this.loadingModal.find( '.exelearning-loading-modal__error-text' ).text( message );
			this.loadingModal.find( '.exelearning-loading-modal__close' )[0].focus();
		},

		setSavingState: function( saving ) {
			this.isSaving = saving;
			// A save shortcut can leave keyboard focus behind the loading overlay.
			this.iframe.prop( 'inert', saving );
			if ( this.saveBtn.length ) {
				this.saveBtn.prop( 'disabled', saving );
				this.saveBtn.html(
					'<span class="dashicons dashicons-wordpress"></span> ' +
					( saving
						? ( exelearningEditorVars.i18n?.saving || 'Saving...' )
						: ( exelearningEditorVars.i18n?.saveToWordPress || 'Save to WordPress' ) )
				);
			}
			if ( saving ) {
				this.showLoadingModal();
			} else {
				this.hideLoadingModal();
			}
		},

		open: function( attachmentId ) {
			if ( ! attachmentId ) {
				console.error( 'No attachment ID provided' );
				return;
			}

			this.currentAttachmentId = attachmentId;
			this.documentReady = false;
			this.clearExport();
			this.editorOrigin = '*';

			const baseEditorUrl =
				exelearningEditorVars.editorPageUrl +
				'&attachment_id=' + attachmentId +
				'&_wpnonce=' + exelearningEditorVars.editorNonce;

			if ( this.modal.length && this.iframe.length ) {
				this.modal.show();
				this.isOpen = true;
				$( 'body' ).addClass( 'exelearning-editor-open' );
				this.saveBtn.prop( 'disabled', true );
				this.saveBtn.html(
					'<span class="dashicons dashicons-wordpress"></span> ' +
					( exelearningEditorVars.i18n?.saveToWordPress || 'Save to WordPress' )
				);

				// The authenticated bootstrap supplies the attachment as initialProjectUrl.
				this.iframe.attr( 'src', baseEditorUrl );
				this.editorOrigin = this.getEditorOrigin();
			} else {
				window.open( baseEditorUrl, '_blank', 'width=900,height=700' );
			}
		},

		checkUnsavedChanges: function() {
			if ( this.hasUnsavedChanges ) {
				return true;
			}
			try {
				const iframeWindow = this.iframe[0]?.contentWindow;
				const dm = iframeWindow?.eXeLearning?.app?.project?._yjsBridge?.documentManager;
				if ( dm && dm.isDirty ) {
					return true;
				}
			} catch ( e ) {}
			return false;
		},

		close: function( skipConfirm ) {
			if ( ! this.isOpen ) {
				return;
			}

			if ( ! skipConfirm && this.checkUnsavedChanges() ) {
				const message = exelearningEditorVars.i18n?.unsavedChanges ||
					'You have unsaved changes. Are you sure you want to close?';
				if ( ! window.confirm( message ) ) {
					return;
				}
			}

			// Replace the iframe with a fresh clone to destroy all event listeners
			// (including the editor's beforeunload addEventListener) without
			// triggering a "Leave site?" dialog on navigation.
			var iframeEl = this.iframe[0];
			if ( iframeEl ) {
				var newIframe = iframeEl.cloneNode( false );
				newIframe.inert = false;
				newIframe.src = 'about:blank';
				iframeEl.parentNode.replaceChild( newIframe, iframeEl );
				this.iframe = $( newIframe );
			}

			var wasShowingLoader = this.isSaving || ( skipConfirm === true );
			this.modal.hide();
			this.isOpen = false;
			this.documentReady = false;
			this.hasUnsavedChanges = false;
			$( 'body' ).removeClass( 'exelearning-editor-open' );
			this.currentAttachmentId = null;
			this.clearExport();
			this.isSaving = false;
			if ( this.saveBtn.length ) {
				this.saveBtn.prop( 'disabled', false );
				this.saveBtn.html(
					'<span class="dashicons dashicons-wordpress"></span> ' +
					( exelearningEditorVars.i18n?.saveToWordPress || 'Save to WordPress' )
				);
			}
			this.refreshMediaLibrary();
			if ( wasShowingLoader ) {
				var self = this;
				this.hideTimer = setTimeout( function() {
					self.hideLoadingModal();
				}, 1500 );
			} else {
				this.hideLoadingModal();
			}
		},

		clearExport: function() {
			clearTimeout( this.exportTimer );
			this.exportTimer = null;
			this.exportRequestId = null;
		},

		requestSave: function() {
			if ( ! this.documentReady || this.isSaving || ! this.iframe.length ) {
				return;
			}

			this.setSavingState( true );
			this.exportRequestId = this.nextRequestId( 'export' );
			// Only the editor gets a deadline. An upload may already have reached WordPress.
			this.exportTimer = setTimeout( () => {
				this.clearExport();
				this.hasUnsavedChanges = true;
				this.setSavingState( false );
				this.showLoadingError( exelearningEditorVars.i18n?.exportTimeout || this.saveFailedText() );
			}, 60000 );
			this.postToEditor( {
				type: 'REQUEST_EXPORT',
				data: { format: 'elpx' },
				requestId: this.exportRequestId,
			} );
		},

		handleMessage: async function( event ) {
			const data = event.data;
			const iframeWindow = this.iframe[0]?.contentWindow;

			if ( ! data || ! data.type || ! iframeWindow || event.source !== iframeWindow ) {
				// The standalone editor page relays Ctrl+S through its own window.
				if (
					data?.source === 'wp-exe-editor' &&
					data.type === 'request-save' &&
					event.source === window &&
					event.origin === window.location.origin
				) {
					this.requestSave();
				}
				return;
			}

			if ( this.editorOrigin !== '*' && event.origin !== this.editorOrigin ) {
				return;
			}

			switch ( data.type ) {
				case 'EXELEARNING_READY':
					if ( this.exportRequestId ) {
						this.clearExport();
						this.setSavingState( false );
					}
					this.documentReady = false;
					this.saveBtn.prop( 'disabled', true );
					this.postToEditor( {
						type: 'CONFIGURE',
						requestId: this.nextRequestId( 'configure' ),
						data: {
							hideUI: {
								fileMenu: true,
								saveButton: true,
								userMenu: true,
							},
						},
					} );
					break;

				case 'DOCUMENT_LOAD_ERROR':
				case 'DOCUMENT_LOADED':
					this.documentReady = data.type === 'DOCUMENT_LOADED' && data.projectImported === true;
					if ( ! this.documentReady && this.exportRequestId ) {
						this.clearExport();
						this.setSavingState( false );
					}
					this.saveBtn.prop( 'disabled', ! this.documentReady || this.isSaving );
					if ( this.documentReady ) {
						this.hasUnsavedChanges = !! data.isDirty;
					} else {
						this.showLoadingError( exelearningEditorVars.i18n?.loadFailed ||
							'Could not open the project. Saving is disabled.' );
					}
					break;

				case 'EXELEARNING_EVENT':
					if ( data.event === 'PROJECT_DIRTY' ) {
						this.hasUnsavedChanges = true;
					}
					break;

				case 'request-save':
					if ( data.source === 'wp-exe-editor' ) {
						this.requestSave();
					}
					break;

				case 'EXPORT_FILE':
				case 'REQUEST_EXPORT_ERROR':
					if ( ! this.exportRequestId || data.requestId !== this.exportRequestId ) {
						return;
					}
					this.clearExport();
					if ( data.type === 'REQUEST_EXPORT_ERROR' || data.error ||
						! ( data.bytes instanceof ArrayBuffer || ArrayBuffer.isView( data.bytes ) ) || ! data.bytes.byteLength ) {
						this.setSavingState( false );
						this.showLoadingError( data.error || this.saveFailedText() );
						return;
					}
					await this.handleExportFile( data );
					break;
			}
		},

		handleExportFile: async function( payload ) {
			const frame = this.iframe[0];
			const format = 'elpx';
			const filename = payload.filename || 'project.elpx';
			const mimeType = payload.mimeType || 'application/zip';
			try {
				const blob = new Blob( [ payload.bytes ], { type: mimeType } );
				const formData = new FormData();
				formData.append( 'file', blob, filename );
				formData.append( 'format', format );

				const endpoint = this.currentAttachmentId
					? `${ exelearningEditorVars.restUrl }/save/${ this.currentAttachmentId }`
					: `${ exelearningEditorVars.restUrl }/create`;

				const response = await fetch( endpoint, {
					method: 'POST',
					headers: { 'X-WP-Nonce': exelearningEditorVars.nonce },
					body: formData,
					credentials: 'same-origin',
				} ).catch( () => null );

				// An error page from the web server (413, 502) is not JSON.
				const result = await response?.json().catch( () => null );
				if ( frame !== this.iframe[0] ) {
					return;
				}
				if ( ! response || ( response.ok && typeof result?.success !== 'boolean' ) ||
					( ! result && response.status >= 500 ) ) {
					throw new Error( exelearningEditorVars.i18n?.saveUnknown || this.saveFailedText() );
				}
				if ( ! response.ok || result?.success !== true ) {
					throw new Error( result?.message || `${ this.saveFailedText() } (${ response.status })` );
				}

				this.onSaveComplete( {
					attachmentId: result.attachment_id || result.attachmentId || this.currentAttachmentId,
					previewUrl: result.preview_url || result.previewUrl || null,
				} );
				this.hasUnsavedChanges = false;
				this.close( true );
			} catch ( error ) {
				if ( frame !== this.iframe[0] ) {
					return;
				}
				this.hasUnsavedChanges = true;
				console.error( 'ExeLearningEditor: Save failed', error );
				this.setSavingState( false );
				this.showLoadingError( error.message || this.saveFailedText() );
			}
		},

		defaultFilenameForFormat: function( format ) {
			if ( format === 'elpx' ) {
				return 'project.elpx';
			}
			if ( format === 'epub3' || format === 'epub' ) {
				return 'project.epub';
			}
			return 'project.zip';
		},

		mimeForFilename: function( filename ) {
			if ( filename.endsWith( '.epub' ) ) {
				return 'application/epub+zip';
			}
			return 'application/zip';
		},

		downloadExport: function( bytes, filename, mimeType ) {
			const blob = new Blob( [ bytes ], { type: mimeType } );
			const url = URL.createObjectURL( blob );
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = filename;
			document.body.appendChild( link );
			link.click();
			document.body.removeChild( link );
			URL.revokeObjectURL( url );
		},

		onSaveComplete: function( data ) {
			if ( data.attachmentId ) {
				this.refreshAttachment( data.attachmentId, data.previewUrl );
				this.updateBlockPreview( data.attachmentId, data.previewUrl );
			}
			this.refreshMediaLibrary();
		},

		updateBlockPreview: function( attachmentId, previewUrl ) {
			if ( ! attachmentId || ! previewUrl || ! wp.data ) {
				return;
			}

			// wp.data can be loaded on screens without the block editor.
			const blockEditor = wp.data.select( 'core/block-editor' );
			if ( ! blockEditor || ! blockEditor.getBlocks ) {
				return;
			}

			let updated = false;
			// getBlocks() returns the top level only: walk into groups and columns.
			const visit = ( blocks ) => {
				blocks.forEach( ( block ) => {
					if (
						block.name === 'exelearning/elp-upload' &&
						block.attributes.attachmentId === attachmentId
					) {
						// A preview URL means the saved package has a preview now.
						wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes(
							block.clientId,
							{ previewUrl, hasPreview: true }
						);
						updated = true;
					}
					visit( block.innerBlocks || [] );
				} );
			};
			visit( blockEditor.getBlocks() );

			if ( updated && wp.data.select( 'core/editor' ) ) {
				wp.data.dispatch( 'core/editor' ).savePost();
			}

			if ( updated && previewUrl ) {
				this.ensurePreviewLoaded( previewUrl );
			}
		},

		ensurePreviewLoaded: function( previewUrl ) {
			setTimeout( function() {
				// Blocks render in the editor-canvas iframe when the editor is
				// iframed (every block on API v3), otherwise in this document.
				const canvas = document.querySelector( 'iframe[name="editor-canvas"]' );
				const roots = [ document, canvas && canvas.contentDocument ].filter( Boolean );
				const iframes = roots.flatMap( function( root ) {
					return Array.from( root.querySelectorAll( '.exelearning-block-preview iframe' ) );
				} );
				iframes.forEach( function( iframe ) {
					try {
						const doc = iframe.contentDocument;
						const src = iframe.getAttribute( 'src' );
						// Only this save's preview: other packages' are not ours.
						if ( src && src !== previewUrl ) {
							return;
						}
						// Unreadable means cross-origin (content origin), not empty,
						// and still parsing is not empty either: restarting those
						// would only load them twice.
						if ( ! doc || doc.readyState === 'loading' ) {
							return;
						}
						// Load from the URL, never as srcdoc: package page links are
						// relative and must resolve against the proxy, not wp-admin.
						if ( ! doc.body || doc.body.innerHTML.length === 0 ) {
							iframe.src = previewUrl;
						}
					} catch ( e ) {}
				} );
			}, 2000 );
		},

		refreshAttachment: function( attachmentId, previewUrl ) {
			if ( ! wp.media ) {
				return;
			}

			try {
				const attachment = wp.media.attachment( attachmentId );
				if ( attachment && ! attachment.destroyed ) {
					attachment.fetch().done( function() {
						try {
							if ( previewUrl ) {
								const exeData = attachment.get( 'exelearning' ) || {};
								exeData.preview_url = previewUrl;
								attachment.set( 'exelearning', exeData, { silent: true } );
							}

							$( '.attachment-details .thumbnail' )
								.removeClass( 'exelearning-details-preview-added' )
								.removeClass( 'exelearning-details-no-preview' );

							$( '.exelearning-preview-actions, .exelearning-preview-link, .exelearning-metadata, .exelearning-edit-button' ).remove();

							if ( attachment && ! attachment.destroyed ) {
								attachment.trigger( 'change' );
							}
						} catch ( e ) {
							console.warn( 'ExeLearningEditor: Error updating attachment', e );
						}
					} ).fail( function() {
						console.warn( 'ExeLearningEditor: Failed to fetch attachment', attachmentId );
					} );
				}
			} catch ( e ) {
				console.warn( 'ExeLearningEditor: Error refreshing attachment', e );
			}
		},

		refreshMediaLibrary: function() {
			if ( wp.media && wp.media.frame ) {
				try {
					wp.media.frame.content.get().collection.props.set( { ignore: + new Date() } );
				} catch ( e ) {}
			}
		},
	};

	$( document ).ready( function() {
		ExeLearningEditor.init();
		window.ExeLearningEditor = ExeLearningEditor;
	} );
} )( jQuery );
