<?php
/**
 * File upload handler for eXeLearning files.
 *
 * This class validates and extracts .elpx packages upon upload.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning_Elp_Upload_Handler.
 *
 * Processes .elpx package uploads.
 */
class ExeLearning_Elp_Upload_Handler {

	/**
	 * When true, the global wp_handle_upload filter skips ELP extraction.
	 *
	 * The REST API routes its uploads through wp_handle_upload() and then
	 * extracts/reprocesses the file itself. Without this guard the global filter
	 * would extract the same file a second time, leaving an orphaned directory.
	 *
	 * @var bool
	 */
	private static $processing_suspended = false;

	/**
	 * Suspend (or resume) ELP processing inside the wp_handle_upload filter.
	 *
	 * @param bool $suspended Whether to skip processing.
	 */
	public static function suspend_processing( $suspended ) {
		self::$processing_suspended = (bool) $suspended;
	}

	/**
	 * Whether ELP processing is currently suspended.
	 *
	 * @return bool
	 */
	public static function is_processing_suspended() {
		return self::$processing_suspended;
	}

	/**
	 * Registers the upload filter.
	 */
	public function register() {
		add_filter( 'wp_handle_upload', array( $this, 'process_elp_upload' ) );
		add_action( 'delete_attachment', array( $this, 'exelearning_delete_extracted_folder' ) );

		add_action( 'add_attachment', array( $this, 'save_elp_metadata' ) );
	}

	/**
	 * Processes .elpx package uploads.
	 *
	 * Checks if the uploaded file is a valid .elpx (zip) package, verifies its structure,
	 * and extracts it to a secure folder with a unique hash.
	 *
	 * @param array $upload The upload data.
	 *
	 * @return array|WP_Error Modified upload data or WP_Error on failure.
	 */
	public function process_elp_upload( $upload ) {
		$file = $upload['file'];
		$ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		// Process only .elpx files (.elp is no longer supported).
		if ( 'elpx' !== $ext ) {
			return $upload;
		}

		// The REST API handles its own validation/extraction; skip to avoid a
		// duplicate extraction (and orphaned directory) for the same file.
		if ( self::is_processing_suspended() ) {
			return $upload;
		}

		// Validate the package using the ELP File Service.
		$elp_service = new ExeLearning_Elp_File_Service();
		$result      = $elp_service->validate_elp_file( $file );

		if ( is_wp_error( $result ) ) {
			wp_delete_file( $file );
			// Return an array with an 'error' key (the contract wp_handle_upload
			// callers expect); returning a WP_Error here would make callers that
			// access $upload['error']/$upload['file'] fatal under PHP 8.
			return array( 'error' => $result->get_error_message() );
		}

		// Determine a secure destination folder. microtime()+wp_rand() keeps the
		// hash unique even for two uploads of the same path within one second.
		$upload_dir  = wp_upload_dir();
		$unique_hash = sha1( $file . microtime( true ) . wp_rand() );
		$destination = trailingslashit( $upload_dir['basedir'] ) . 'exelearning/' . $unique_hash . '/';

		if ( ! wp_mkdir_p( $destination ) ) {
			wp_delete_file( $file );
			return array( 'error' => __( 'Failed to create directory for extracted files.', 'exelearning' ) );
		}

		// Create security .htaccess to block direct access.
		$this->create_security_htaccess();

		// Extract the file.
		$extract_result = $elp_service->extract( $file, $destination );
		if ( is_wp_error( $extract_result ) ) {
			// Remove any partially extracted files so a rejected upload leaves no
			// orphaned directory behind.
			ExeLearning_Filesystem::recursive_delete( $destination );
			wp_delete_file( $file );
			return array( 'error' => $extract_result->get_error_message() );
		}

		// Check if index.html exists (only version 3 files have it).
		$has_preview = file_exists( $destination . 'index.html' );

		$post_data = array(
			'post_excerpt' => $elp_service->get_title(),       // Title goes to caption.
			'post_content' => $elp_service->get_description(), // Description goes to content.
		);

		// Store metadata in a transient for later use.
		$metadata = array(
			'_exelearning_title'         => $elp_service->get_title(),
			'_exelearning_description'   => $elp_service->get_description(),
			'_exelearning_license'       => $elp_service->get_license(),
			'_exelearning_language'      => $elp_service->get_language(),
			'_exelearning_resource_type' => $elp_service->get_learning_resource_type(),
			'_exelearning_extracted'     => $unique_hash,
			'_exelearning_version'       => $elp_service->get_version(),
			'_exelearning_has_preview'   => $has_preview ? '1' : '0',
		);

		// Allow integrations to enrich metadata (required keys are preserved).
		$metadata = ExeLearning_Elp_File_Service::filter_metadata( $metadata, $file, $elp_service );

		$transient_key = 'exelearning_data_' . md5( $file );

		set_transient(
			$transient_key,
			array(
				'post_data' => $post_data,
				'metadata'  => $metadata,
			),
			300
		);

		return $upload;
	}

	/**
	 * Saves ELP metadata to the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function save_elp_metadata( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return;
		}

		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( 'elpx' !== $ext ) {
			return;
		}

		$transient_key = 'exelearning_data_' . md5( $file );
		$data          = get_transient( $transient_key );

		if ( $data ) {
			// Update main attachment fields.
			wp_update_post(
				array_merge(
					array( 'ID' => $attachment_id ),
					$data['post_data']
				)
			);

			// Save additional metadata.
			foreach ( $data['metadata'] as $key => $value ) {
				update_post_meta( $attachment_id, $key, $value );
			}

			delete_transient( $transient_key );

			/**
			 * Fires after ELPX metadata has been saved to the attachment.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $attachment_id WordPress attachment ID.
			 * @param array $metadata      Final metadata array that was saved.
			 */
			do_action( 'exelearning_after_elpx_metadata_saved', $attachment_id, $data['metadata'] );
		}
	}

	/**
	 * Deletes the extracted folder associated with an attachment.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function exelearning_delete_extracted_folder( $post_id ) {
		$directory = get_post_meta( $post_id, '_exelearning_extracted', true );

		// Only a well-formed hash may name a folder: anything else ('..', '')
		// would resolve outside the attachment's own extraction.
		if ( ExeLearning_Content_Hash_Aliases::is_valid_hash( $directory ) ) {
			$upload_dir = wp_upload_dir();
			$full_path  = trailingslashit( $upload_dir['basedir'] ) . 'exelearning/' . $directory . '/';

			if ( is_dir( $full_path ) ) {
				ExeLearning_Filesystem::recursive_delete( $full_path );
			}
		}
	}

	/**
	 * Creates a security .htaccess file to control direct access to extracted content.
	 *
	 * Script-capable documents (HTML, SVG, XML) are blocked from direct access and
	 * must be served through the secure proxy, which sends a hardened CSP — a
	 * directly-served .svg/.xml would otherwise run script in the WordPress origin.
	 * Non-executable static assets (CSS, JS, raster images, fonts, media) are
	 * allowed for direct serving, which avoids 403/404 errors on hosted
	 * environments where the web server intercepts requests with static file
	 * extensions.
	 */
	private function create_security_htaccess() {
		self::write_security_htaccess();
	}

	/**
	 * Writes the security .htaccess for the exelearning uploads directory.
	 *
	 * Exposed as a static helper so other entry points (e.g. the reprocessor for
	 * existing attachments) can guarantee the guard file exists without
	 * duplicating its contents. See create_security_htaccess() for the rationale
	 * behind the allow-list.
	 */
	public static function write_security_htaccess() {
		$upload_dir    = wp_upload_dir();
		$htaccess_path = trailingslashit( $upload_dir['basedir'] ) . 'exelearning/.htaccess';

		$htaccess_content = <<<'HTACCESS'
# Security: Control direct access to eXeLearning extracted content
# Package documents (HTML, SVG, XML, PDF) must go through the secure proxy
# controller (for CSP / script-blocking headers); other static assets may be
# served directly. NOTE: svg and xml are intentionally NOT in this allow-list.

<IfModule mod_rewrite.c>
    RewriteEngine On

    # Allow non-executable static assets to be served directly
    RewriteCond %{REQUEST_URI} \.(css|js|json|png|jpe?g|gif|webp|ico|woff2?|ttf|eot|otf|mp[34]|webm|og[gv]|wav|zip|txt)$ [NC]
    RewriteRule ^ - [L]

    # Block direct access to everything else (HTML, SVG, XML, etc.)
    RewriteRule ^ - [F,L]
</IfModule>

<IfModule !mod_rewrite.c>
    # Fallback without mod_rewrite: deny all (proxy will still work)
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order deny,allow
        Deny from all
    </IfModule>
</IfModule>
HTACCESS;

		// Only write if the file doesn't exist or its content has changed.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( file_exists( $htaccess_path ) && file_get_contents( $htaccess_path ) === $htaccess_content ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $htaccess_path, $htaccess_content );
	}
}
