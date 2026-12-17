/**
 * Toolbar and poster behavior for embedded eXeLearning packages.
 *
 * One enqueued script serves shortcode and block controls, including embeds
 * inserted after load. Each click stays within its own embed container.
 */
( function () {
	'use strict';

	// Only the package frames rendered by the plugin can request a player.
	if ( window.exeExternalMediaHost ) {
		var attach = function ( frame ) {
			if ( ! frame.matches( '[data-exe-player] > iframe[sandbox]' ) || frame.dataset.exeAttached ) {
				return;
			}
			window.exeExternalMediaHost.attach( frame, { inline: true, policy: { strict: true } } );
			frame.dataset.exeAttached = '1';
		};
		document.querySelectorAll( '[data-exe-player] > iframe' ).forEach( attach );
		document.addEventListener( 'load', function ( event ) {
			if ( event.target.tagName === 'IFRAME' ) {
				attach( event.target );
			}
		}, true );
	}

	/**
	 * Promote a deferred frame: load it, reveal it and drop the poster.
	 *
	 * In poster mode the iframe ships with its URL in `data-src` and hidden, so the
	 * package is downloaded only when the visitor asks for it. Called both by the
	 * poster itself and by the fullscreen button, which must not expand a hidden
	 * frame that has no document yet.
	 *
	 * @param {Element} container The embed.
	 * @return {void}
	 */
	function activate( container ) {
		var iframe = container.querySelector( '.exelearning-iframe' );
		if ( ! iframe ) {
			return;
		}

		var deferred = iframe.getAttribute( 'data-src' );
		if ( deferred && ! iframe.getAttribute( 'src' ) ) {
			iframe.setAttribute( 'src', deferred );
		}

		iframe.style.display = '';

		var poster = container.querySelector( '.exelearning-poster' );
		if ( poster ) {
			poster.style.display = 'none';
		}
	}

	/**
	 * Take the embed frame fullscreen, whatever the browser calls it.
	 *
	 * @param {Element} container The embed.
	 * @return {void}
	 */
	function fullscreen( container ) {
		var iframe = container.querySelector( '.exelearning-iframe' );
		if ( ! iframe ) {
			return;
		}

		// The inline player is a sibling of the package frame.
		var player = iframe.closest( '[data-exe-player]' ) || iframe;
		if ( player.requestFullscreen ) {
			player.requestFullscreen();
		} else if ( player.webkitRequestFullscreen ) {
			player.webkitRequestFullscreen();
		} else if ( player.msRequestFullscreen ) {
			player.msRequestFullscreen();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}

		var control = target.closest( '.exelearning-poster, .exelearning-fullscreen-btn' );
		if ( ! control ) {
			return;
		}

		var container = control.closest( '.exelearning-preview, .exelearning-block-frontend' );
		if ( ! container ) {
			return;
		}

		// The fullscreen button in poster mode loads and reveals the frame first:
		// expanding a hidden, srcless frame would fill the screen with nothing.
		activate( container );

		if ( control.classList.contains( 'exelearning-fullscreen-btn' ) ) {
			fullscreen( container );
		}
	} );
}() );
