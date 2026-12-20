<?php
/**
 * Public export-only bootstrap for the embedded eXeLearning editor.
 *
 * Hooks `template_redirect` so that any visitor (logged-in or not) can load
 * a stripped-down version of the static editor inside a hidden iframe. The
 * page exposes only the protocol needed to invoke `SharedExporters.quickExport()`
 * for the requested format and post the resulting bytes back to the opener
 * window via `postMessage`. There is no save endpoint and no user data.
 *
 * Front-end script `wp-exe-download.js` is the only intended caller.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning_Export_Bootstrap.
 */
class ExeLearning_Export_Bootstrap {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_endpoint' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ), 0 );
	}

	/**
	 * Register the public-facing query var and rewrite rule.
	 */
	public function register_endpoint() {
		add_rewrite_rule(
			'^exelearning/export/?$',
			'index.php?exe_export=1',
			'top'
		);
		add_rewrite_tag( '%exe_export%', '1' );
	}

	/**
	 * Build the URL that loads the export bootstrap for a given attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function url_for( $attachment_id ) {
		return add_query_arg(
			array(
				'exe_export'    => '1',
				'attachment_id' => absint( $attachment_id ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Render the bootstrap page if the request matches.
	 */
	public function maybe_render() {
		if ( ! $this->request_matches() ) {
			return;
		}

		$this->send( $this->build_page() );
	}

	/**
	 * Build the export bootstrap document for the current request.
	 *
	 * Split out of maybe_render() so it can be exercised: everything up to this
	 * point is ordinary composition, while sending the result ends the process.
	 *
	 * @return string The assembled HTML document.
	 */
	public function build_page() {
		$attachment_id = $this->resolve_attachment_id();
		$this->assert_valid_attachment( $attachment_id );

		$elp_url         = wp_get_attachment_url( $attachment_id );
		$editor_base_url = EXELEARNING_PLUGIN_URL . 'dist/static';
		$template        = $this->load_editor_template();

		return $this->inject_bootstrap_payload( $template, $attachment_id, $elp_url, $editor_base_url );
	}

	/**
	 * Send the document and end the request.
	 *
	 * @param string $html Assembled HTML document.
	 * @return void
	 */
	protected function send( $html ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Bootstrap HTML composed from trusted plugin template + sanitized inputs.
		echo $html;
		exit;
	}

	/**
	 * Whether the current request targets the export endpoint.
	 *
	 * @return bool
	 */
	private function request_matches() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only public endpoint, no state mutation.
		if ( ! empty( $_GET['exe_export'] ) ) {
			return true;
		}
		return ! empty( get_query_var( 'exe_export' ) );
	}

	/**
	 * Resolve and validate the requested attachment id, dying on missing input.
	 *
	 * @return int
	 */
	private function resolve_attachment_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$attachment_id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0;
		if ( ! $attachment_id ) {
			wp_die( esc_html__( 'No attachment specified.', 'exelearning' ), '', array( 'response' => 400 ) );
		}
		return $attachment_id;
	}

	/**
	 * Ensure the attachment exists and is an eXeLearning source file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function assert_valid_attachment( $attachment_id ) {
		$attachment = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			wp_die( esc_html__( 'Attachment not found.', 'exelearning' ), '', array( 'response' => 404 ) );
		}

		$file = get_attached_file( $attachment_id );
		$ext  = $file ? strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) : '';
		if ( 'elpx' !== $ext ) {
			wp_die( esc_html__( 'This file is not an eXeLearning file (.elpx).', 'exelearning' ), '', array( 'response' => 400 ) );
		}
	}

	/**
	 * Load the static editor HTML template from disk.
	 *
	 * @return string
	 */
	private function load_editor_template() {
		$static_index = ExeLearning_Editor_Bundle::get_path() . 'index.html';
		if ( ! ExeLearning_Editor_Bundle::is_available() ) {
			wp_die( esc_html__( 'Static eXeLearning editor not installed.', 'exelearning' ), '', array( 'response' => 503 ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$template = file_get_contents( $static_index );
		if ( false === $template || '' === $template ) {
			wp_die( esc_html__( 'Failed to load editor template.', 'exelearning' ), '', array( 'response' => 500 ) );
		}
		return $template;
	}

	/**
	 * Inject the WordPress export configuration, base tag and asset URL
	 * rewrites into the static editor template.
	 *
	 * @param string $template        Raw static editor HTML.
	 * @param int    $attachment_id   Attachment ID.
	 * @param string $elp_url         URL of the .elpx attachment to import.
	 * @param string $editor_base_url Absolute plugin URL of the static editor.
	 * @return string Patched HTML ready to send to the browser.
	 */
	private function inject_bootstrap_payload( $template, $attachment_id, $elp_url, $editor_base_url ) {
		$config = array(
			'mode'          => 'WordPressExport',
			'attachmentId'  => $attachment_id,
			'elpUrl'        => $elp_url,
			'editorBaseUrl' => $editor_base_url,
		);

		$bridge_url = EXELEARNING_PLUGIN_URL . 'assets/js/wp-exe-bridge.js';

		$script = sprintf(
			'
                window.__WP_EXE_CONFIG__ = %1$s;
                window.__EXE_STATIC_MODE__ = true;
                window.__EXE_WP_MODE__ = true;
                window.__EXE_EXPORT_MODE__ = true;
                window.__EXE_EMBEDDING_CONFIG__ = {
                    basePath: %2$s,
                    initialProjectUrl: %3$s,
                    usePackageTheme: true,
                    parentOrigin: window.location.origin,
                    trustedOrigins: [window.location.origin],
                    hideUI: { fileMenu: true, saveButton: true, userMenu: true },
                };
            ',
			wp_json_encode( $config ),
			wp_json_encode( $editor_base_url ),
			wp_json_encode( $elp_url )
		);
		// Standalone document without a theme header: print only our handle, with
		// the config inline before it. The bridge stays deferred.
		$handle = 'exelearning-export-bridge';
		wp_register_script( $handle, $bridge_url, array(), EXELEARNING_VERSION, false );
		wp_enqueue_script( $handle );
		wp_script_add_data( $handle, 'strategy', 'defer' );
		wp_add_inline_script( $handle, $script, 'before' );

		// ponytail: WordPress < 6.3 ignores the loading strategy; drop this
		// fallback once "Requires at least" reaches 6.3.
		$legacy_defer = static function ( $tag, $tag_handle ) use ( $handle ) {
			// $tag also holds the inline config before it; only the tag with a src
			// gets the attribute.
			if ( $handle !== $tag_handle || preg_match( '/<script\b[^>]*\sdefer\b/', $tag ) ) {
				return $tag;
			}
			return preg_replace( '/<script\b([^>]*\ssrc=)/', '<script defer$1', $tag, 1 );
		};
		$is_legacy    = version_compare( get_bloginfo( 'version' ), '6.3', '<' );
		if ( $is_legacy ) {
			add_filter( 'script_loader_tag', $legacy_defer, 10, 2 );
		}
		ob_start();
		wp_print_scripts( array( $handle ) );
		$inject = ob_get_clean();
		if ( $is_legacy ) {
			remove_filter( 'script_loader_tag', $legacy_defer, 10 );
		}

		// Inject config and our bridge before </head>.
		$template = str_replace( '</head>', $inject . '</head>', $template );

		// Add <base> tag so relative asset paths resolve to the static editor
		// directory rather than the current page URL. Mirrors the same pattern
		// used by admin/views/editor-bootstrap.php.
		$base_tag = sprintf( '<base href="%s/">', esc_url( $editor_base_url ) );
		$template = preg_replace( '/(<head[^>]*>)/i', '$1' . $base_tag, $template, 1 );

		// Rewrite explicit `./` relative paths to absolute plugin URLs.
		return preg_replace(
			'/(?<=["\'])\.\//',
			esc_url( $editor_base_url ) . '/',
			$template
		);
	}
}
