/** Relay the WordPress save shortcut. The editor owns the document and export protocol. */
( function() {
	'use strict';

	const targetOrigin = window.__EXE_EMBEDDING_CONFIG__?.parentOrigin;
	if ( ! targetOrigin || window.parent === window || window.__EXE_EXPORT_MODE__ ) {
		return;
	}

	function requestSave() {
		window.parent.postMessage( { source: 'wp-exe-editor', type: 'request-save' }, targetOrigin );
	}

	document.addEventListener( 'keydown', ( event ) => {
		if ( ( event.ctrlKey || event.metaKey ) && event.key.toLowerCase() === 's' ) {
			event.preventDefault();
			requestSave();
		}
	} );

	window.wpExeBridge = { config: window.__WP_EXE_CONFIG__, requestSave };
} )();
