<?php
/**
 * Tests for the HTML ExeLearning_Export_Bootstrap hands to the browser.
 *
 * ExportBootstrapTest covers the request guards. This file covers what happens
 * once a request is accepted: loading the bundled editor template and patching
 * it so the export-only editor boots against this WordPress install.
 *
 * maybe_render() ends in exit() after tearing down output buffering, so the
 * tests drive the private steps it composes.
 *
 * @package Exelearning
 */

/**
 * Class ExportBootstrapPayloadTest.
 *
 * @covers ExeLearning_Export_Bootstrap
 */
class ExportBootstrapPayloadTest extends WP_UnitTestCase {

	/**
	 * Test instance.
	 *
	 * @var ExeLearning_Export_Bootstrap
	 */
	private $bootstrap;

	/**
	 * Absolute plugin URL of the bundled editor.
	 *
	 * @var string
	 */
	private $editor_base_url;

	/**
	 * Attachment files to remove on tear down.
	 *
	 * @var string[]
	 */
	private $export_cleanup_paths = array();

	/**
	 * Set up test fixtures.
	 */
	public function set_up() {
		parent::set_up();
		// Each standalone document is a new request with a fresh script queue.
		$GLOBALS['wp_scripts'] = null;
		$this->bootstrap            = new ExeLearning_Export_Bootstrap();
		$this->editor_base_url      = EXELEARNING_PLUGIN_URL . 'dist/static';
		$this->export_cleanup_paths = array();
		$_GET                       = array();
	}

	/**
	 * Hand the plugin back its real bundle after tests that swapped it out.
	 */
	public function tear_down() {
		ExeLearning_Bundle_Fixture::destroy();
		$_GET = array();
		foreach ( $this->export_cleanup_paths as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
		parent::tear_down();
	}

	/**
	 * The export configuration is injected as valid JSON the editor can read.
	 */
	public function test_the_export_configuration_is_injected_as_json() {
		$html = $this->inject( '<html><head><title>x</title></head><body></body></html>', 4242, 'https://example.org/f.elpx' );

		$this->assertStringContainsString( 'usePackageTheme: true', $html );
		$this->assertMatchesRegularExpression( '/window\.__WP_EXE_CONFIG__ = (\{.*?\});/s', $html );
		preg_match( '/window\.__WP_EXE_CONFIG__ = (\{.*?\});/s', $html, $matches );
		$config = json_decode( $matches[1], true );

		$this->assertSame(
			array(
				'mode'          => 'WordPressExport',
				'attachmentId'  => 4242,
				'elpUrl'        => 'https://example.org/f.elpx',
				'editorBaseUrl' => $this->editor_base_url,
			),
			$config
		);
		$this->assertStringContainsString( 'window.__EXE_EXPORT_MODE__ = true;', $html );
	}

	/**
	 * The bridge script is loaded from the plugin, cache-busted by version.
	 */
	public function test_the_bridge_script_is_loaded_from_the_plugin() {
		wp_enqueue_script( 'unrelated-theme-script', 'https://example.org/theme.js' );
		$html = $this->inject( '<html><head></head></html>' );

		$this->assertStringContainsString(
			esc_url( EXELEARNING_PLUGIN_URL . 'assets/js/wp-exe-bridge.js?ver=' . EXELEARNING_VERSION ),
			$html
		);
		// Deferred, so the bridge initializes after the editor's own scripts.
		$this->assertMatchesRegularExpression( '#<script(?=[^>]*\sdefer)[^>]*wp-exe-bridge\.js#', $html );
		$this->assertStringNotContainsString( 'https://example.org/theme.js', $html );
		// The config is printed inline before the bridge that reads it.
		$this->assertStringContainsString( 'exelearning-export-bridge-js-before', $html );
		$this->assertLessThan( strpos( $html, 'wp-exe-bridge.js' ), strpos( $html, 'window.__WP_EXE_CONFIG__' ) );
		$this->assertSame( 1, substr_count( $html, 'wp-exe-bridge.js' ) );
	}

	/**
	 * WordPress 6.1 and 6.2 ignore the loading strategy, so a filter scoped to
	 * the bridge adds defer to its tag only, not to the inline config printed in
	 * the same tag string, and removes itself afterwards.
	 */
	public function test_the_bridge_is_deferred_on_wordpress_before_6_3() {
		global $wp_version;
		$real_version = $wp_version;
		$wp_version   = '6.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		// Stand in for pre-6.3 core, which prints no defer of its own.
		$strip = static function ( $tag ) {
			return str_replace( ' defer', '', $tag );
		};
		add_filter( 'script_loader_tag', $strip, 5 );

		try {
			$html = $this->inject( '<html><head></head></html>' );
		} finally {
			remove_filter( 'script_loader_tag', $strip, 5 );
			$wp_version = $real_version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertMatchesRegularExpression( '#<script defer[^>]*wp-exe-bridge\.js#', $html );
		$this->assertSame( 1, preg_match_all( '#\sdefer(?=[\s>])#', $html ), 'Only the bridge tag, once.' );
		$this->assertFalse( has_filter( 'script_loader_tag', $strip ) );
	}

	/**
	 * Everything is inserted inside <head>, before the closing tag, so the
	 * editor sees the configuration before its own bundles run.
	 */
	public function test_the_payload_is_inserted_inside_the_head() {
		$html = $this->inject( '<html><head><meta charset="utf-8"></head><body>page</body></html>' );

		$this->assertLessThan(
			strpos( $html, '</head>' ),
			strpos( $html, '__WP_EXE_CONFIG__' ),
			'The configuration must be part of the document head.'
		);
	}

	/**
	 * A single <base> tag is added right after <head> so the editor's relative
	 * asset paths resolve inside the bundled build, not against the page URL.
	 */
	public function test_a_single_base_tag_points_at_the_bundled_editor() {
		$html = $this->inject( '<html><head lang="es"><title>t</title></head><body></body></html>' );

		$expected = '<base href="' . esc_url( $this->editor_base_url ) . '/">';
		$this->assertSame( 1, substr_count( $html, $expected ) );
		$this->assertStringContainsString( '<head lang="es">' . $expected, $html );
	}

	/**
	 * Explicit `./` prefixes in attributes are rewritten to absolute plugin
	 * URLs, which the <base> tag alone does not cover.
	 */
	public function test_relative_asset_paths_are_rewritten_to_absolute_urls() {
		$html = $this->inject( '<html><head></head><body><script src="./app/bundle.js"></script></body></html>' );

		$this->assertStringContainsString(
			'src="' . esc_url( $this->editor_base_url ) . '/app/bundle.js"',
			$html
		);
		$this->assertStringNotContainsString( 'src="./app/bundle.js"', $html );
	}

	/**
	 * An attachment URL that cannot be resolved is still emitted as valid JSON
	 * (null), not as a broken literal.
	 */
	public function test_a_missing_attachment_url_is_encoded_as_null() {
		$html = $this->inject( '<html><head></head></html>', 7, false );

		$this->assertStringContainsString( '"elpUrl":false', $html );
		$this->assertStringContainsString( 'initialProjectUrl: false', $html );
	}

	/**
	 * The endpoint URL carries the export signal and the attachment id.
	 */
	public function test_url_for_carries_the_export_signal() {
		$url = ExeLearning_Export_Bootstrap::url_for( 99 );

		$this->assertStringContainsString( 'exe_export=1', $url );
		$this->assertStringContainsString( 'attachment_id=99', $url );
		$this->assertStringStartsWith( home_url( '/' ), $url );
	}

	/**
	 * Without the bundled editor there is nothing to serve, and the request is
	 * refused with a 503 instead of rendering a broken page.
	 */
	public function test_loading_the_template_fails_when_the_editor_is_not_bundled() {
		ExeLearning_Bundle_Fixture::create_empty();

		$method = new ReflectionMethod( ExeLearning_Export_Bootstrap::class, 'load_editor_template' );
		$method->setAccessible( true );

		$this->expectException( WPDieException::class );
		$method->invoke( $this->bootstrap );
	}

	/** A truncated index is a template error in both editor entry points. */
	public function test_export_rejects_an_empty_template() {
		ExeLearning_Bundle_Fixture::create();
		ExeLearning_Bundle_Fixture::write( 'index.html', '' );
		$_GET = array(
			'exe_export'    => '1',
			'attachment_id' => (string) $this->make_elpx_attachment(),
		);

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( esc_html__( 'Failed to load editor template.', 'exelearning' ) );
		$this->bootstrap->build_page();
	}

	/** A direct export request must reject an editor with legacy preview privileges. */
	public function test_export_rejects_an_incompatible_editor() {
		ExeLearning_Bundle_Fixture::create();
		ExeLearning_Bundle_Fixture::delete( 'app/preview.html' );
		$_GET = array(
			'exe_export'    => '1',
			'attachment_id' => (string) $this->make_elpx_attachment(),
		);

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( esc_html__( 'Static eXeLearning editor not installed.', 'exelearning' ) );
		$this->bootstrap->build_page();
	}

	/**
	 * With the bundle in place the template is read from disk as an HTML
	 * document ready to be patched.
	 */
	public function test_the_template_is_read_from_the_bundled_editor() {
		ExeLearning_Bundle_Fixture::create();

		$method = new ReflectionMethod( ExeLearning_Export_Bootstrap::class, 'load_editor_template' );
		$method->setAccessible( true );

		$template = $method->invoke( $this->bootstrap );

		$this->assertIsString( $template );
		$this->assertStringContainsString( '</head>', $template );
	}

	/**
	 * The whole export document, composed the way a real request composes it.
	 *
	 * maybe_render() used to do this inline and then exit, so the composition
	 * could only ever be tested one private step at a time.
	 */
	public function test_the_export_page_is_built_for_the_requested_attachment() {
		ExeLearning_Bundle_Fixture::create();
		$attachment_id = $this->make_elpx_attachment();
		$_GET          = array(
			'exe_export'    => '1',
			'attachment_id' => (string) $attachment_id,
		);

		$html = $this->bootstrap->build_page();

		$this->assertStringContainsString( '</head>', $html );
		$this->assertStringContainsString( 'window.__WP_EXE_CONFIG__', $html );
		$this->assertStringContainsString( '"WordPressExport"', $html );
		$this->assertStringContainsString( (string) $attachment_id, $html );
		$this->assertStringContainsString( 'wp-exe-bridge.js', $html );
	}

	/**
	 * A request naming no attachment is refused before anything is composed.
	 */
	public function test_building_the_export_page_needs_an_attachment() {
		ExeLearning_Bundle_Fixture::create();
		$_GET = array( 'exe_export' => '1' );

		$this->expectException( WPDieException::class );
		$this->bootstrap->build_page();
	}

	/**
	 * So is a request naming something that is not an .elpx.
	 */
	public function test_building_the_export_page_needs_an_elpx() {
		ExeLearning_Bundle_Fixture::create();
		$_GET = array(
			'exe_export'    => '1',
			'attachment_id' => (string) $this->factory->post->create(),
		);

		$this->expectException( WPDieException::class );
		$this->bootstrap->build_page();
	}

	/**
	 * Create an .elpx attachment on disk.
	 *
	 * @return int Attachment ID.
	 */
	private function make_elpx_attachment() {
		$attachment_id = $this->factory->attachment->create();
		$upload        = wp_upload_dir();
		$path          = trailingslashit( $upload['basedir'] ) . 'export-' . $attachment_id . '.elpx';
		file_put_contents( $path, 'fixture' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		update_attached_file( $attachment_id, $path );
		$this->export_cleanup_paths[] = $path;

		return $attachment_id;
	}

	/**
	 * The template is read from wherever the bundle helper points, which is
	 * what keeps every editor path resolving through a single place.
	 */
	public function test_the_template_comes_from_the_bundle_directory() {
		ExeLearning_Bundle_Fixture::create();
		ExeLearning_Bundle_Fixture::write( 'index.html', '<html><head></head><body>marcador</body></html>' );

		$method = new ReflectionMethod( ExeLearning_Export_Bootstrap::class, 'load_editor_template' );
		$method->setAccessible( true );

		$this->assertStringContainsString( 'marcador', $method->invoke( $this->bootstrap ) );
	}

	// ------------------------------------------------------------------
	// Helpers.
	// ------------------------------------------------------------------

	/**
	 * Run the private payload injection against an arbitrary template.
	 *
	 * @param string       $template      Raw editor HTML.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|false $elp_url       Attachment URL, or false when unresolved.
	 * @return string Patched HTML.
	 */
	private function inject( $template, $attachment_id = 1, $elp_url = 'https://example.org/project.elpx' ) {
		$method = new ReflectionMethod( ExeLearning_Export_Bootstrap::class, 'inject_bootstrap_payload' );
		$method->setAccessible( true );

		return $method->invoke( $this->bootstrap, $template, $attachment_id, $elp_url, $this->editor_base_url );
	}
}
