/* eXeLearning Media Modal - Updated 2026-06-02 (process-as-eXeLearning button) */
jQuery( document ).ready( function( $ ) {

    // Localized strings from PHP (via wp_localize_script)
    var strings = window.exelearningMediaStrings || {};

    function attribute( value ) {
        return esc( value ).replace( /"/g, '&quot;' );
    }

    // REST settings for the one-click "Process as eXeLearning" action.
    var settings = window.exelearningMediaSettings || {};

    // Cache buster to avoid stale iframe content
    var cacheBuster = Date.now();

    // Escape a value for safe insertion into HTML. Attachment titles/filenames
    // and .elpx metadata are attacker-controlled (a low-privileged uploader can
    // set them), and below they are concatenated into markup injected via
    // jQuery .html()/.after(); without escaping that is a stored XSS sink that
    // runs in the viewing admin's session.
    function esc( value ) {
        return $( '<div>' ).text( null === value || undefined === value ? '' : String( value ) ).html();
    }

    // Function to replace thumbnail with a preview iframe
    function replaceElpThumbnail() {
        $( '.attachment-preview.type-application' ).each( function() {
            var $preview = $( this );
            var $thumbnail = $preview.find( '.thumbnail' );
            var $attachment = $preview.closest( '.attachment' );

            // Check if already processed
            if ( $thumbnail.hasClass( 'exelearning-preview-added' ) || $thumbnail.hasClass( 'exelearning-no-preview' ) ) {
                return;
            }

            // Find the attachment model
            var attachmentId = $attachment.data( 'id' );
            if ( ! attachmentId ) {
                return;
            }

            var attachment = wp.media.attachment( attachmentId );
            if ( ! attachment || ! attachment.get( 'exelearning' ) ) {
                return;
            }

            var metadata = attachment.get( 'exelearning' );

            // Add class to parent for CSS targeting
            $attachment.addClass( 'exelearning-attachment' );

            // Check if this file has a preview (version 3 files with index.html)
            if ( ! metadata.has_preview || ! metadata.preview_url ) {
                // Mark as processed but show version info instead
                $thumbnail.addClass( 'exelearning-no-preview' );
                var versionText = metadata.version === 2 ? 'v2 (source)' : 'v' + metadata.version;
                $thumbnail.find( '.centered' ).after(
                    '<div class="exelearning-version-badge">' +
                    'eXe ' + esc( versionText ) +
                    '</div>'
                );
                return;
            }

            // Mark as processed
            $thumbnail.addClass( 'exelearning-preview-added' );

            // Get filename for overlay
            var filename = attachment.get( 'filename' ) || attachment.get( 'title' ) || '';

            // Wait for the thumbnail to get its proper size from CSS (4:3 aspect ratio)
            // Then calculate scale based on actual container size
            setTimeout( function() {
                var containerWidth = $thumbnail.width() || 200;
                var containerHeight = $thumbnail.height() || 150;

                // Iframe renders at full size, then scaled down
                var iframeW = 1200;
                var iframeH = 900;
                var scale = Math.min( containerWidth / iframeW, containerHeight / iframeH );

                // Create wrapper div with iframe and filename overlay
                // Add cache buster to prevent stale content
                var iframeSrc = metadata.preview_url + ( metadata.preview_url.indexOf( '?' ) > -1 ? '&' : '?' ) + '_cb=' + cacheBuster;

                $thumbnail.html(
                    '<div class="exelearning-preview-wrapper">' +
                        '<iframe src="' + attribute( iframeSrc ) + '" ' +
                        'style="' +
                            'width: ' + iframeW + 'px; ' +
                            'height: ' + iframeH + 'px; ' +
                            'transform: scale(' + scale + '); ' +
                            'transform-origin: 0 0;" ' +
                        'scrolling="no" ' +
                        'sandbox="' + attribute( strings.sandbox || '' ) + '" ' +
                        'referrerpolicy="no-referrer"></iframe>' +
                    '</div>' +
                    '<div class="exelearning-filename-overlay">' + esc( filename ) + '</div>'
                );
            }, 50 );
        });
    }

    // Function to add preview in the attachment details panel
    function addElpPreviewToDetails() {
        var $detailsThumbnail = $( '.attachment-details .thumbnail' );

        if ( $detailsThumbnail.length === 0 ) {
            return;
        }

        // Check if already processed
        if ( $detailsThumbnail.hasClass( 'exelearning-details-preview-added' ) || $detailsThumbnail.hasClass( 'exelearning-details-no-preview' ) ) {
            return;
        }

        // Try multiple ways to get the attachment
        var attachment = null;
        var attachmentId = null;

        // Method 1: Try from selection
        var selection = wp.media.frame && wp.media.frame.state() && wp.media.frame.state().get( 'selection' );
        if ( selection && selection.first() ) {
            attachment = selection.first();
            attachmentId = attachment.get( 'id' );
        }

        // Method 2: Try from URL parameter 'item'
        if ( ! attachmentId ) {
            var urlParams = new URLSearchParams( window.location.search );
            attachmentId = urlParams.get( 'item' );
        }

        // Method 3: Try from data attribute on details wrapper
        if ( ! attachmentId ) {
            var $wrapper = $detailsThumbnail.closest( '.attachment-details' );
            if ( $wrapper.length > 0 && $wrapper.data( 'id' ) ) {
                attachmentId = $wrapper.data( 'id' );
            }
        }

        if ( ! attachmentId ) {
            return;
        }

        // Get attachment from wp.media if not already have it
        if ( ! attachment || ! attachment.get( 'exelearning' ) ) {
            attachment = wp.media.attachment( parseInt( attachmentId, 10 ) );

            // If attachment data not loaded yet, fetch it
            if ( ! attachment.get( 'id' ) ) {
                attachment.fetch().done( function() {
                    // Re-run after fetch completes
                    setTimeout( addElpPreviewToDetails, 100 );
                });
                return;
            }
        }

        if ( ! attachment || ! attachment.get( 'exelearning' ) ) {
            // Unprocessed eXeLearning candidate (e.g. a .zip or a not-yet-processed
            // .elpx): offer a one-click "Process as eXeLearning" button.
            if ( attachment && attachment.get( 'exelearningReprocessable' ) ) {
                addProcessButtonToDetails( attachment, $detailsThumbnail );
            }
            return;
        }

        var metadata = attachment.get( 'exelearning' );

        // Build metadata HTML
        var metaHtml = '';
        if ( metadata.license || metadata.language || metadata.resource_type || metadata.version ) {
            metaHtml = '<div class="exelearning-metadata" style="margin-top: 15px; padding: 10px; background: #f5f5f5; border-radius: 4px;">';
            metaHtml += '<strong style="display: block; margin-bottom: 5px;">' + ( strings.info || 'eXeLearning Info' ) + '</strong>';
            if ( metadata.version ) {
                metaHtml += '<div><small>' + ( strings.version || 'Version:' ) + ' ' + esc( metadata.version ) + ( metadata.version === 2 ? ' ' + ( strings.sourceFile || '(source file)' ) : ' ' + ( strings.exported || '(exported)' ) ) + '</small></div>';
            }
            if ( metadata.license ) {
                metaHtml += '<div><small>' + ( strings.license || 'License:' ) + ' ' + esc( metadata.license ) + '</small></div>';
            }
            if ( metadata.language ) {
                metaHtml += '<div><small>' + ( strings.language || 'Language:' ) + ' ' + esc( metadata.language ) + '</small></div>';
            }
            if ( metadata.resource_type ) {
                metaHtml += '<div><small>' + ( strings.type || 'Type:' ) + ' ' + esc( metadata.resource_type ) + '</small></div>';
            }
            metaHtml += '</div>';
        }

        // Check if this file has a preview
        if ( ! metadata.has_preview || ! metadata.preview_url ) {
            // Mark as processed but show info message instead
            $detailsThumbnail.addClass( 'exelearning-details-no-preview' );
            $detailsThumbnail.after(
                '<div class="exelearning-no-preview-notice" style="margin-top: 10px; padding: 10px; background: #fff3cd; border: 1px solid #ffc107; border-radius: 4px; font-size: 12px;">' +
                '<strong>' + ( strings.noPreview || 'No preview available' ) + '</strong><br>' +
                ( strings.noPreviewDesc || 'This is an eXeLearning v2 source file (.elp). To view the content, open it in eXeLearning and export it as HTML.' ) +
                '</div>' + metaHtml
            );

            // Still add the edit button for v2 files
            addEditButton( attachment, $detailsThumbnail );
            return;
        }

        // Mark as processed
        $detailsThumbnail.addClass( 'exelearning-details-preview-added' );

        // Replace image with a scaled iframe (zoom out)
        // Container 4:3 aspect ratio for proper preview
        var containerWidth = 320;
        var containerHeight = 240;
        var iframeWidth = 1200;
        var iframeHeight = 900;
        var scale = containerWidth / iframeWidth;

        // Set fixed dimensions on thumbnail container to prevent overflow
        $detailsThumbnail.css({
            'width': containerWidth + 'px',
            'height': containerHeight + 'px',
            'max-width': containerWidth + 'px',
            'max-height': containerHeight + 'px',
            'overflow': 'hidden',
            'margin-bottom': '15px'
        });

        // Add cache buster to prevent stale content
        var detailsIframeSrc = metadata.preview_url + ( metadata.preview_url.indexOf( '?' ) > -1 ? '&' : '?' ) + '_cb=' + cacheBuster;

        $detailsThumbnail.html(
            '<div class="exelearning-preview-container" style="' +
                'width: ' + containerWidth + 'px; ' +
                'height: ' + containerHeight + 'px; ' +
                'overflow: hidden; ' +
                'border: 1px solid #ddd; ' +
                'border-radius: 4px; ' +
                'background: #f5f5f5; ' +
                'position: relative;">' +
                '<iframe src="' + attribute( detailsIframeSrc ) + '" ' +
                    'style="' +
                        'width: ' + iframeWidth + 'px; ' +
                        'height: ' + iframeHeight + 'px; ' +
                        'border: none; ' +
                        'transform: scale(' + scale + '); ' +
                        'transform-origin: 0 0; ' +
                        'pointer-events: none;" ' +
                    'scrolling="no" ' +
                    'sandbox="' + attribute( strings.sandbox || '' ) + '" ' +
                    'referrerpolicy="no-referrer"></iframe>' +
            '</div>'
        );

        // Build and insert elements in correct order after thumbnail
        // Order: Preview → Edit button → Preview in new tab → Metadata
        var $insertPoint = $detailsThumbnail;

        // Add "Edit in eXeLearning" button if user can edit
        addEditButton( attachment, $insertPoint );

        // Add "Preview in new tab" link after the edit button
        var $previewLink = $(
            '<div class="exelearning-preview-link" style="margin-top: 10px;">' +
                '<a href="' + attribute( metadata.viewer_url || metadata.preview_url ) + '" target="_blank" rel="noopener noreferrer" class="button" style="width: 100%; text-align: center;">' +
                esc( strings.previewNewTab || 'Preview in new tab' ) + '</a>' +
            '</div>'
        );
        // Find the edit button in the parent container and insert after it
        var $editBtn = $detailsThumbnail.parent().find( '.exelearning-edit-button' );
        if ( $editBtn.length > 0 ) {
            $editBtn.after( $previewLink );
            $insertPoint = $previewLink;
        } else {
            $insertPoint.after( $previewLink );
            $insertPoint = $previewLink;
        }

        // Add metadata at the end (after buttons)
        if ( metaHtml ) {
            var $meta = $( metaHtml );
            $insertPoint.after( $meta );
        }
    }

    // Function to add "Edit in eXeLearning" button
    function addEditButton( attachment, $container ) {
        // Check if editing is available
        if ( ! attachment.get( 'exelearningCanEdit' ) ) {
            return;
        }

        // Check if button already exists
        if ( $container.siblings( '.exelearning-edit-button' ).length > 0 ) {
            return;
        }

        var editUrl = attachment.get( 'exelearningEditUrl' );
        var attachmentId = attachment.get( 'id' );

        var $editButton = $( '<button type="button" class="button button-primary exelearning-edit-button" style="margin-top: 10px; width: 100%;">' +
            ( strings.editInExe || 'Edit in eXeLearning' ) + '</button>' );

        $editButton.on( 'click', function( e ) {
            e.preventDefault();

            // Use the ExeLearningEditor modal if available
            if ( window.ExeLearningEditor && typeof window.ExeLearningEditor.open === 'function' ) {
                window.ExeLearningEditor.open( attachmentId, editUrl );
            } else {
                // Fallback: open in new window
                window.open( editUrl, '_blank', 'width=1200,height=800' );
            }
        });

        // Insert after the container passed to this function
        $container.after( $editButton );
    }

    // Build a "Process as eXeLearning" button element.
    function makeProcessButton( extraClass, extraStyle ) {
        var $btn = $( '<button type="button"></button>' )
            .addClass( 'button button-primary ' + extraClass )
            .attr( 'style', extraStyle )
            .text( strings.processAsExe || 'Process as eXeLearning' );
        $( '<span class="dashicons dashicons-update" style="vertical-align: middle; margin-right: 5px;"></span>' ).prependTo( $btn );
        return $btn;
    }

    // Show an inline error under an anchor element (never use blocking dialogs).
    function showProcessError( $anchor, message ) {
        $anchor.siblings( '.exelearning-process-error' ).remove();
        $( '<div class="exelearning-process-error" style="margin-top: 8px; color: #b32d2e; font-size: 12px;"></div>' )
            .text( message )
            .insertAfter( $anchor );
    }

    // Call the REST reprocess endpoint for an attachment, then refresh the modal.
    function reprocessAttachment( attachmentId, $button ) {
        if ( ! settings.restUrl || ! window.fetch ) {
            return;
        }

        var originalHtml = $button.html();
        $button.prop( 'disabled', true ).text( strings.processing || 'Processing…' );

        fetch( settings.restUrl + '/reprocess/' + attachmentId, {
            method: 'POST',
            headers: { 'X-WP-Nonce': settings.nonce || '' },
            credentials: 'same-origin'
        } ).then( function( resp ) {
            return resp.json().then( function( body ) {
                return { ok: resp.ok, body: body };
            } );
        } ).then( function( res ) {
            var failed = ! res.ok || ( res.body && res.body.code && true !== res.body.success );
            if ( failed ) {
                var msg = ( res.body && res.body.message ) ? res.body.message : ( strings.processFailed || 'This file could not be processed as eXeLearning.' );
                $button.prop( 'disabled', false ).html( originalHtml );
                showProcessError( $button, msg );
                return;
            }

            // Success: refresh the attachment so its prepared data now carries the
            // eXeLearning preview/edit info, then re-render the modal.
            var attachment = wp.media.attachment( attachmentId );
            attachment.set( 'exelearningReprocessable', false );
            attachment.fetch().always( function() {
                $( '.exelearning-process-button, .exelearning-process-button-actions, .exelearning-process-hint, .exelearning-process-error' ).remove();
                $( '.attachment-details .thumbnail' ).removeClass( 'exelearning-details-preview-added exelearning-details-no-preview' );
                $( '.attachment-preview.type-application .thumbnail' ).removeClass( 'exelearning-preview-added exelearning-no-preview' );
                runAllUpdates();
            } );
        } ).catch( function() {
            $button.prop( 'disabled', false ).html( originalHtml );
            showProcessError( $button, strings.processFailed || 'This file could not be processed as eXeLearning.' );
        } );
    }

    // Add the process button + hint under the single-column details thumbnail.
    function addProcessButtonToDetails( attachment, $container ) {
        if ( $container.siblings( '.exelearning-process-button' ).length > 0 ) {
            return;
        }

        var attachmentId = attachment.get( 'id' );
        var $button      = makeProcessButton( 'exelearning-process-button', 'margin-top: 10px; width: 100%;' );
        var $hint        = $( '<div class="exelearning-process-hint" style="margin-top: 8px; font-size: 12px; color: #646970;"></div>' )
            .text( strings.notProcessed || 'eXeLearning file (not processed yet)' );

        $button.on( 'click', function( e ) {
            e.preventDefault();
            reprocessAttachment( attachmentId, $button );
        } );

        $container.after( $button );
        $button.after( $hint );
    }

    // Add the process button into the two-column attachment-info actions row.
    function insertProcessButtonInActions( attachment, $attachmentInfo ) {
        if ( attachment.get( 'exelearning' ) || ! attachment.get( 'exelearningReprocessable' ) ) {
            return;
        }

        if ( $attachmentInfo.find( '.exelearning-process-button-actions' ).length > 0 ) {
            return;
        }

        var $actions = $attachmentInfo.find( '.actions' );
        if ( $actions.length === 0 ) {
            return;
        }

        var attachmentId = attachment.get( 'id' );
        var $button      = makeProcessButton( 'exelearning-process-button-actions', 'display: inline-block; margin-bottom: 10px; padding: 6px 12px; font-size: 13px;' );

        $button.on( 'click', function( e ) {
            e.preventDefault();
            reprocessAttachment( attachmentId, $button );
        } );

        $actions.prepend( $button );
    }

    // Function to add "Edit in eXeLearning" button to the two-column attachment details view
    function addEditButtonToAttachmentInfo() {
        var $attachmentInfo = $( '.attachment-info' );

        if ( $attachmentInfo.length === 0 ) {
            return;
        }

        // Check if button already exists
        if ( $attachmentInfo.find( '.exelearning-edit-button-actions' ).length > 0 ) {
            return;
        }

        // Get the attachment ID from multiple sources
        var attachmentId = null;

        // Try to get from the attachment details wrapper
        var $wrapper = $attachmentInfo.closest( '.attachment-details' );
        if ( $wrapper.length > 0 && $wrapper.data( 'id' ) ) {
            attachmentId = $wrapper.data( 'id' );
        }

        // Try to get from URL parameter 'item' (grid view selection)
        if ( ! attachmentId ) {
            var urlParams = new URLSearchParams( window.location.search );
            attachmentId = urlParams.get( 'item' );
        }

        // Try to get from URL parameter 'post' (edit attachment page)
        if ( ! attachmentId ) {
            var urlParams = new URLSearchParams( window.location.search );
            attachmentId = urlParams.get( 'post' );
        }

        // Try to get from the "edit more details" link href
        if ( ! attachmentId ) {
            var $editLink = $attachmentInfo.find( 'a[href*="post.php?post="]' );
            if ( $editLink.length > 0 ) {
                var match = $editLink.attr( 'href' ).match( /post=(\d+)/ );
                if ( match ) {
                    attachmentId = match[1];
                }
            }
        }

        // Try to get from the "view attachment" link href
        if ( ! attachmentId ) {
            var $viewLink = $attachmentInfo.find( 'a[href*="attachment_id="]' );
            if ( $viewLink.length > 0 ) {
                var match = $viewLink.attr( 'href' ).match( /attachment_id=(\d+)/ );
                if ( match ) {
                    attachmentId = match[1];
                }
            }
        }

        // Try to get from the media frame selection
        if ( ! attachmentId && wp.media && wp.media.frame ) {
            var state = wp.media.frame.state();
            if ( state ) {
                var selection = state.get( 'selection' );
                if ( selection && selection.first() ) {
                    attachmentId = selection.first().get( 'id' );
                }
            }
        }

        if ( ! attachmentId ) {
            return;
        }

        // Convert to integer
        attachmentId = parseInt( attachmentId, 10 );

        // Fetch attachment data
        var attachment = wp.media.attachment( attachmentId );

        // Wait for the attachment to be fetched if needed
        var applyButtons = function() {
            insertEditButtonInActions( attachment, $attachmentInfo );
            insertProcessButtonInActions( attachment, $attachmentInfo );
        };

        if ( ! attachment.get( 'id' ) ) {
            attachment.fetch().done( applyButtons );
        } else {
            applyButtons();
        }
    }

    // Helper function to insert the edit button into the actions div
    function insertEditButtonInActions( attachment, $attachmentInfo ) {
        // Check if this is an eXeLearning file
        if ( ! attachment.get( 'exelearningCanEdit' ) ) {
            return;
        }

        // Check if button already exists
        if ( $attachmentInfo.find( '.exelearning-edit-button-actions' ).length > 0 ) {
            return;
        }

        var editUrl = attachment.get( 'exelearningEditUrl' );
        var attachmentId = attachment.get( 'id' );

        // Find the actions div
        var $actions = $attachmentInfo.find( '.actions' );
        if ( $actions.length === 0 ) {
            return;
        }

        // Create the edit button - styled prominently
        var $editButton = $(
            '<a href="' + editUrl + '" class="button button-primary exelearning-edit-button-actions" ' +
            'style="display: inline-block; margin-bottom: 10px; padding: 6px 12px; font-size: 13px;">' +
            ( strings.editInExe || 'Edit in eXeLearning' ) + '</a>' +
            '<br>'
        );

        $editButton.on( 'click', function( e ) {
            e.preventDefault();

            // Use the ExeLearningEditor modal if available
            if ( window.ExeLearningEditor && typeof window.ExeLearningEditor.open === 'function' ) {
                window.ExeLearningEditor.open( attachmentId, editUrl );
            } else {
                // Fallback: open in new window
                window.open( editUrl, '_blank', 'width=1200,height=800' );
            }
        });

        // Insert at the beginning of the actions div
        $actions.prepend( $editButton );
    }

    // Run all update functions
    function runAllUpdates() {
        replaceElpThumbnail();
        addElpPreviewToDetails();
        addEditButtonToAttachmentInfo();
    }

    // Observe DOM changes to detect when attachments are added
    var observer = new MutationObserver( function() {
        runAllUpdates();
    });

    observer.observe( document.body, {
        childList: true,
        subtree: true
    });

    // Also run when the modal opens
    if ( wp.media ) {
        wp.media.view.Modal.prototype.on( 'open', function() {
            setTimeout( runAllUpdates, 100 );
        });
    }

    // Run on page load with multiple delays to catch async-loaded content
    runAllUpdates();
    setTimeout( runAllUpdates, 300 );
    setTimeout( runAllUpdates, 800 );
    setTimeout( runAllUpdates, 1500 );
});
