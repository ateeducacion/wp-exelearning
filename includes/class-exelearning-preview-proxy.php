<?php
/**
 * Whole-snapshot opaque editor-preview routes.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Registers authenticated management and public capability routes.
 */
class ExeLearning_Preview_Proxy {

	/** REST namespace. */
	const NAMESPACE = 'exelearning/v1';

	/** UUIDv4 route pattern. */
	const PREVIEW_ID_PATTERN = ExeLearning_Preview_Snapshot_Store::ID_PATTERN;

	/** Scriptable document types. */
	const SCRIPTABLE_TYPES = array( 'text/html', 'image/svg+xml', 'application/xml', 'application/xhtml+xml', 'application/pdf', 'text/xml' );

	/** Sandbox CSP for scriptable resources. */
	const SANDBOX_CSP = 'sandbox ' . ExeLearning_Content_Proxy::SANDBOX . " allow-presentation; default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com; child-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'";

	/**
	 * Snapshot store.
	 *
	 * @var ExeLearning_Preview_Snapshot_Store
	 */
	private $store;

	/**
	 * Create the preview route provider.
	 *
	 * @param ExeLearning_Preview_Snapshot_Store|null $store Store override for tests.
	 */
	public function __construct( $store = null ) {
		$this->store = $store;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Register the minimal whole-snapshot contract. */
	public function register_routes() {
		// Pluggable functions such as wp_hash() are available only after plugin load.
		$this->store ??= new ExeLearning_Preview_Snapshot_Store();
		register_rest_route(
			self::NAMESPACE,
			'/preview-session/(?P<attachmentId>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'replace_preview' ),
					'permission_callback' => array( $this, 'can_manage_preview' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/preview-session/(?P<attachmentId>\d+)/(?P<previewId>' . self::PREVIEW_ID_PATTERN . ')',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_preview' ),
					'permission_callback' => array( $this, 'can_manage_preview' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/preview/(?P<previewId>' . self::PREVIEW_ID_PATTERN . ')(?:/(?P<file>.*))?',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'serve_preview' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'file' => array( 'default' => 'index.html' ) ),
			)
		);
	}

	/**
	 * Check edit permission for the attachment in a management request.
	 *
	 * WordPress cookie authentication validates `X-WP-Nonce` before this callback.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function can_manage_preview( $request ) {
		$id = absint( ExeLearning_Content_Proxy::route_param( $request, 'attachmentId' ) );
		return current_user_can( 'upload_files' ) && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * Store a complete uploaded snapshot.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function replace_preview( $request ) {
		$files = $request->get_file_params();
		$file  = isset( $files['snapshot'] ) ? $files['snapshot'] : null;
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE )
			|| empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'missing_snapshot', 'Missing preview snapshot.', array( 'status' => 400 ) );
		}
		$attachment_id = absint( ExeLearning_Content_Proxy::route_param( $request, 'attachmentId' ) );
		$preview_id    = sanitize_text_field( (string) $request->get_param( 'previewId' ) );
		$result        = $this->store->replace(
			get_current_user_id(),
			$attachment_id,
			$file['tmp_name'],
			$preview_id ? $preview_id : null
		);
		if ( is_wp_error( $result ) ) {
			$status = array(
				'preview_forbidden' => 403,
				'missing_preview'   => 404,
				'preview_too_large' => 413,
				'preview_storage'   => 500,
			);
			$result->add_data( array( 'status' => $status[ $result->get_error_code() ] ?? 400 ) );
			return $result;
		}
		return new WP_REST_Response(
			array(
				'previewId'  => $result,
				'previewUrl' => rest_url( self::NAMESPACE . '/preview/' . $result . '/index.html' ),
			),
			200
		);
	}

	/**
	 * Delete an owner-scoped snapshot.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_preview( $request ) {
		$result = $this->store->delete(
			get_current_user_id(),
			absint( ExeLearning_Content_Proxy::route_param( $request, 'attachmentId' ) ),
			(string) ExeLearning_Content_Proxy::route_param( $request, 'previewId' )
		);
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 403 ) );
			return $result;
		}
		return new WP_REST_Response( null, $result ? 204 : 404 );
	}

	/**
	 * Stream a public capability file with hardening headers.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return never
	 */
	public function serve_preview( $request ) {
		header_remove( 'Access-Control-Allow-Credentials' );
		header_remove( 'X-WP-Nonce' );
		$file = $this->store->get(
			(string) ExeLearning_Content_Proxy::route_param( $request, 'previewId' ),
			(string) ( ExeLearning_Content_Proxy::route_param( $request, 'file' ) ?? 'index.html' )
		);
		if ( null === $file ) {
			$this->not_found();
			return;
		}

		// Send documents whole and never reuse a previous revision.
		if ( in_array( $file['mime'], self::SCRIPTABLE_TYPES, true ) ) {
			$this->send_headers( $file['mime'], $file['size'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Direct capability streaming.
			readfile( $file['path'] );
			$this->finish();
			return;
		}

		$this->send_headers( $file['mime'], null );
		ExeLearning_Asset_Response::send( $file['path'], $file['size'], $file['etag'] );
		$this->finish();
	}

	/**
	 * Send a hardened not-found response.
	 *
	 * @return never
	 */
	private function not_found() {
		status_header( 404 );
		$this->send_headers( 'text/plain; charset=utf-8', 9 );
		echo 'Not found'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant plain text.
		$this->finish();
	}

	/**
	 * End the request once a capability response has been written.
	 *
	 * Isolated like ExeLearning_Admin_Styles::finish_request() and
	 * ExeLearning_Editor::send_and_exit(): exit() would end the PHPUnit process,
	 * so a test subclass overrides this to let the streaming paths -- the
	 * hardening headers, the 304/206/416 tiers, the byte window -- be asserted
	 * on at all.
	 *
	 * @return void
	 */
	protected function finish() {
		exit;
	}

	/**
	 * Send response hardening headers.
	 *
	 * @param string   $mime MIME type.
	 * @param int|null $size Content length, or null when the asset response supplies it.
	 */
	private function send_headers( $mime, $size ) {
		$utf8 = in_array( $mime, array( 'text/html', 'text/css', 'application/javascript', 'application/json' ), true );
		header( 'Content-Type: ' . $mime . ( $utf8 ? '; charset=utf-8' : '' ) );
		if ( null !== $size ) {
			header( 'Content-Length: ' . (int) $size );
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( null === $size ? 'Cache-Control: private, no-cache' : 'Cache-Control: no-store' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()' );
		header( 'Access-Control-Allow-Origin: *' );
		if ( in_array( $mime, self::SCRIPTABLE_TYPES, true ) ) {
			header( 'Content-Security-Policy: ' . ( 'text/html' === $mime ? self::SANDBOX_CSP : ExeLearning_Content_Proxy::DATA_CSP ) );
		}
	}
}
