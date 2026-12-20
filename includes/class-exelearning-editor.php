<?php
/**
 * Editor integration class for eXeLearning.
 *
 * Handles the fullscreen editor modal for editing .elpx packages.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning_Editor.
 *
 * Manages the eXeLearning editor integration in WordPress.
 */
class ExeLearning_Editor {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_editor_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_scripts' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_scripts_for_blocks' ) );
		add_action( 'admin_footer', array( $this, 'render_editor_modal_container' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'add_edit_capability' ), 10, 3 );

		// Start output buffering early if we're on the editor page.
		// This must happen before any output to capture deprecation warnings.
		$this->maybe_start_buffer();
	}

	/**
	 * Start output buffering if we're on the editor page.
	 */
	private function maybe_start_buffer() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || 'exelearning-editor' !== $_GET['page'] ) {
			return;
		}

		// Buffer stray output (notices, echoes); it is discarded before the editor
		// document is sent, so the site's error settings are left untouched.
		ob_start();

		// Register to render the page and discard buffered output (very early priority).
		add_action( 'admin_init', array( $this, 'render_editor_page_and_exit' ), -999 );
	}

	/**
	 * Render the editor page and exit, discarding any buffered output.
	 */
	public function render_editor_page_and_exit() {
		// Discard any buffered output (warnings, notices, etc.).
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$this->render_editor_page();
	}

	/**
	 * Register a hidden admin page for the editor.
	 */
	public function register_editor_page() {
		// Use empty string instead of null to avoid PHP 8.x deprecation warnings.
		// Empty string creates a hidden page the same way null does.
		add_submenu_page(
			'', // No parent - hidden page (empty string instead of null for PHP 8.x compatibility).
			__( 'eXeLearning Editor', 'exelearning' ),
			__( 'eXeLearning Editor', 'exelearning' ),
			'upload_files',
			'exelearning-editor',
			array( $this, 'editor_page_placeholder' )
		);
	}

	/**
	 * Placeholder callback for the hidden editor page.
	 *
	 * The actual rendering is handled by render_editor_page_and_exit() in admin_init.
	 * This is just a placeholder to avoid WordPress internal issues with string callbacks.
	 */
	public function editor_page_placeholder() {
		// This should never be called because render_editor_page_and_exit() exits early.
		// But if it is called, output nothing.
	}

	/**
	 * Render the editor page (serves the bootstrap HTML).
	 */
	public function render_editor_page() {
		// Clean any output that may have been generated (e.g., deprecation warnings).
		if ( ob_get_level() ) {
			ob_end_clean();
		}

		// Verify nonce.
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'exelearning_editor' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'exelearning' ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'exelearning' ) );
		}

		// Get attachment ID.
		$attachment_id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0;

		if ( ! $attachment_id ) {
			wp_die( esc_html__( 'No attachment specified.', 'exelearning' ) );
		}

		// Verify it's an ELP file.
		$file = get_attached_file( $attachment_id );
		$ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		if ( 'elpx' !== $ext ) {
			wp_die( esc_html__( 'This file is not an eXeLearning file (.elpx).', 'exelearning' ) );
		}

		// Check user can edit this attachment.
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this file.', 'exelearning' ) );
		}

		$this->serve_bootstrap_page( $attachment_id );
	}

	/**
	 * Build the editor bootstrap page and send it, or bail out cleanly.
	 *
	 * The view returns its HTML instead of printing it, so everything with a
	 * side effect — discarding buffered output, the headers, the redirect when
	 * no editor is bundled, and the exit — lives here rather than inside a
	 * template that could then never be exercised by a test.
	 *
	 * @param int $attachment_id Attachment being edited.
	 * @return void
	 */
	protected function serve_bootstrap_page( $attachment_id ) {
		$html = $this->build_bootstrap_page( $attachment_id );

		if ( false === $html ) {
			$this->redirect_and_exit( self::editor_missing_url() );
			return;
		}

		$this->send_and_exit( $html );
	}

	/**
	 * Send the administrator somewhere else and end the request.
	 *
	 * Isolated, like ExeLearning_Admin_Styles::finish_request(), so a test
	 * subclass can drive the decision above without exit() ending the process.
	 *
	 * @param string $location Redirect target URL.
	 * @return void
	 */
	protected function redirect_and_exit( $location ) {
		wp_safe_redirect( $location );
		exit;
	}

	/**
	 * Print the editor document and end the request.
	 *
	 * Everything here is a side effect on the process: discarding whatever was
	 * buffered before (deprecation notices, stray output) so the document
	 * starts at its first byte, the headers, and the exit.
	 *
	 * @param string $html Assembled HTML document.
	 * @return void
	 */
	protected function send_and_exit( $html ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone HTML document composed from the bundled editor and escaped values.
		echo $html;
		exit;
	}

	/**
	 * Render the bootstrap view for an attachment.
	 *
	 * @param int $attachment_id Attachment being edited.
	 * @return string|false The HTML document, or false when no editor is bundled.
	 */
	public function build_bootstrap_page( $attachment_id ) {
		// The view reads the attachment from the query, exactly as it did when
		// it was included directly.
		$_GET['attachment_id'] = (int) $attachment_id;

		return include EXELEARNING_PLUGIN_DIR . 'admin/views/editor-bootstrap.php';
	}

	/**
	 * Settings screen URL that explains a missing editor bundle.
	 *
	 * @return string
	 */
	public static function editor_missing_url() {
		return add_query_arg(
			array(
				'page'           => 'exelearning-settings',
				'editor-missing' => '1',
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Enqueue editor modal scripts on relevant admin pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_editor_scripts( $hook ) {
		// Only load on media pages, post edit screens, and site editor.
		$allowed_hooks = array( 'upload.php', 'post.php', 'post-new.php', 'media.php', 'site-editor.php' );

		if ( ! in_array( $hook, $allowed_hooks, true ) && ! did_action( 'wp_enqueue_media' ) ) {
			return;
		}

		wp_enqueue_script(
			'exelearning-editor',
			EXELEARNING_PLUGIN_URL . 'assets/js/exelearning-editor.js',
			array( 'jquery' ),
			EXELEARNING_VERSION,
			true
		);

		wp_localize_script(
			'exelearning-editor',
			'exelearningEditorVars',
			array(
				'editorPageUrl' => admin_url( 'admin.php?page=exelearning-editor' ),
				'restUrl'       => rest_url( 'exelearning/v1' ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'editorNonce'   => wp_create_nonce( 'exelearning_editor' ),
				'i18n'          => array(
					'editInExelearning' => __( 'Edit in eXeLearning', 'exelearning' ),
					'close'             => __( 'Close', 'exelearning' ),
					'saveToWordPress'   => __( 'Save to WordPress', 'exelearning' ),
					'saving'            => __( 'Saving...', 'exelearning' ),
					'pleaseWait'        => __( 'Please wait while the file is being saved.', 'exelearning' ),
					'loadFailed'        => __( 'Could not open the project. Saving is disabled.', 'exelearning' ),
					'saveFailed'        => __( 'Failed to save the file.', 'exelearning' ),
					'unsavedChanges'    => __( 'You have unsaved changes. Are you sure you want to close?', 'exelearning' ),
				),
			)
		);
	}

	/**
	 * Enqueue editor scripts specifically for the block editor.
	 * This ensures the ExeLearningEditor is available when the block is loaded.
	 */
	public function enqueue_editor_scripts_for_blocks() {
		wp_enqueue_script(
			'exelearning-editor',
			EXELEARNING_PLUGIN_URL . 'assets/js/exelearning-editor.js',
			array( 'jquery' ),
			EXELEARNING_VERSION,
			true
		);

		wp_localize_script(
			'exelearning-editor',
			'exelearningEditorVars',
			array(
				'editorPageUrl' => admin_url( 'admin.php?page=exelearning-editor' ),
				'restUrl'       => rest_url( 'exelearning/v1' ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'editorNonce'   => wp_create_nonce( 'exelearning_editor' ),
				'i18n'          => array(
					'editInExelearning' => __( 'Edit in eXeLearning', 'exelearning' ),
					'close'             => __( 'Close', 'exelearning' ),
					'saveToWordPress'   => __( 'Save to WordPress', 'exelearning' ),
					'saving'            => __( 'Saving...', 'exelearning' ),
					'pleaseWait'        => __( 'Please wait while the file is being saved.', 'exelearning' ),
					'loadFailed'        => __( 'Could not open the project. Saving is disabled.', 'exelearning' ),
					'saveFailed'        => __( 'Failed to save the file.', 'exelearning' ),
					'unsavedChanges'    => __( 'You have unsaved changes. Are you sure you want to close?', 'exelearning' ),
				),
			)
		);
	}

	/**
	 * Render the editor modal container in admin footer.
	 */
	public function render_editor_modal_container() {
		$screen = get_current_screen();

		// Only on relevant screens (media library, post editor, site editor).
		$allowed_screens = array( 'upload', 'post', 'attachment', 'site-editor' );
		if ( ! $screen || ! in_array( $screen->base, $allowed_screens, true ) ) {
			return;
		}
		?>
		<div id="exelearning-editor-modal" class="exelearning-editor-modal" style="display: none;">
			<div class="exelearning-editor-header">
				<div class="exelearning-editor-title">
					<span class="dashicons dashicons-edit"></span>
					<span><?php esc_html_e( 'Edit eXeLearning File', 'exelearning' ); ?></span>
				</div>
				<div class="exelearning-editor-actions">
					<button type="button" id="exelearning-editor-save" class="button button-primary" disabled>
						<span class="dashicons dashicons-wordpress"></span>
						<?php esc_html_e( 'Save to WordPress', 'exelearning' ); ?>
					</button>
					<button type="button" id="exelearning-editor-close" class="button">
						<?php esc_html_e( 'Close', 'exelearning' ); ?>
					</button>
				</div>
			</div>
			<iframe id="exelearning-editor-iframe" class="exelearning-editor-iframe" src="about:blank"></iframe>
		</div>
		<?php
	}

	/**
	 * Add edit capability information to attachment JS data.
	 *
	 * @param array   $response   Attachment data for JS.
	 * @param WP_Post $attachment Attachment post object.
	 * @param array   $meta       Attachment metadata (unused, required by WordPress filter API).
	 * @return array Modified response.
	 */
	public function add_edit_capability( $response, $attachment, $meta ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WordPress filter API.
		// Skip if attachment is not valid.
		if ( ! $attachment || ! isset( $attachment->ID ) || empty( $attachment->ID ) ) {
			return $response;
		}

		// Check if this is an ELP file.
		$file = get_attached_file( $attachment->ID );

		// Skip if file path is not available.
		if ( ! $file || ! is_string( $file ) ) {
			return $response;
		}

		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		if ( 'elpx' !== $ext ) {
			return $response;
		}

		// Add edit capability flag.
		if ( current_user_can( 'edit_post', $attachment->ID ) ) {
			$response['exelearningCanEdit'] = true;
			$response['exelearningEditUrl'] = $this->get_editor_url( $attachment->ID );
		}

		return $response;
	}

	/**
	 * Generate editor URL for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Editor URL.
	 */
	public function get_editor_url( $attachment_id ) {
		return add_query_arg(
			array(
				'page'          => 'exelearning-editor',
				'attachment_id' => $attachment_id,
				'_wpnonce'      => wp_create_nonce( 'exelearning_editor' ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Generate project ID for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Project ID.
	 */
	public function get_project_id( $attachment_id ) {
		return 'wp-attachment-' . $attachment_id;
	}
}
