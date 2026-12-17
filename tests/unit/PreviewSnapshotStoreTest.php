<?php
/**
 * Tests for complete opaque editor-preview snapshots.
 *
 * @package Exelearning
 */

/**
 * Preview snapshot store tests.
 *
 * @covers ExeLearning_Preview_Proxy
 * @covers ExeLearning_Preview_Snapshot_Store
 * @covers ExeLearning_Preview_Zip_Inspector
 * @covers ExeLearning_Asset_Response
 * @covers \ExeLearningWP\ContentDelivery\AssetResponse
 * @covers \ExeLearningWP\ContentDelivery\PreviewArchive
 */
class PreviewSnapshotStoreTest extends WP_UnitTestCase {

	/** @var string Test storage root. */
	private $root;

	/** @var string[] Temporary ZIP paths. */
	private $zip_files = array();

	/** Set up private test storage. */
	public function set_up() {
		parent::set_up();
		$this->root = trailingslashit( get_temp_dir() ) . 'exe-preview-test-' . wp_generate_password( 12, false );
	}

	/** Remove test storage. */
	public function tear_down() {
		$this->remove_tree( $this->root );
		foreach ( $this->zip_files as $file ) {
			@unlink( $file );
		}
		parent::tear_down();
	}

	/** Complete snapshots can be replaced and served by one capability. */
	public function test_create_replace_serve_and_delete() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$id    = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'first' ) ) );
		$this->assertIsString( $id );
		$first = $store->get( $id, 'index.html' );
		$this->assertSame( 'first', file_get_contents( $first['path'] ) );

		$result = $store->replace(
			7,
			42,
			$this->zip( array( 'index.html' => 'second', 'assets/app.js' => 'run()' ) ),
			$id
		);
		$this->assertSame( $id, $result );
		$this->assertSame( 'second', file_get_contents( $store->get( $id, 'index.html' )['path'] ) );
		$this->assertSame( 'application/javascript', $store->get( $id, 'assets/app.js' )['mime'] );
		$this->assertTrue( $store->delete( 7, 42, $id ) );
		$this->assertNull( $store->get( $id, 'index.html' ) );
	}

	/**
	 * The entity tag has to turn over on a refresh that mtime and size alone
	 * cannot see: two publishes inside the same second where the file keeps its
	 * length. Without the snapshot directory's inode in the tag, that case hands
	 * the browser a 304 for the previous bytes and the edit appears not to take.
	 */
	public function test_entity_tag_turns_over_on_a_same_size_refresh() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$id    = $store->replace(
			7,
			42,
			$this->zip( array( 'index.html' => 'x', 'style/main.css' => 'a{color:#111}' ) )
		);
		$before = $store->get( $id, 'style/main.css' )['etag'];

		// Same length, different bytes, published immediately after.
		$store->replace(
			7,
			42,
			$this->zip( array( 'index.html' => 'x', 'style/main.css' => 'a{color:#222}' ) ),
			$id
		);
		$after = $store->get( $id, 'style/main.css' );

		$this->assertNotSame( $before, $after['etag'] );
		$this->assertSame( 'a{color:#222}', file_get_contents( $after['path'] ) );
		$this->assertSame( 13, $after['size'] );
	}

	/**
	 * Range parsing follows the serving contract: a header this server does not
	 * honour as a partial request is IGNORED and answered with a full 200, and
	 * only a valid-but-unmeetable range is a 416.
	 *
	 * @dataProvider range_provider
	 *
	 * @param string $header   Raw Range header.
	 * @param mixed  $expected Expected parse result.
	 */
	public function test_parse_range( $header, $expected ) {
		$this->assertSame( $expected, ExeLearning_Asset_Response::parse_range( $header, 10 ) );
	}

	/**
	 * Range header cases against a ten-byte entity.
	 *
	 * @return array<string,array{0:string,1:mixed}>
	 */
	public function range_provider() {
		return array(
			'window'             => array( 'bytes=2-4', array( 'start' => 2, 'end' => 4 ) ),
			'open ended'         => array( 'bytes=4-', array( 'start' => 4, 'end' => 9 ) ),
			'suffix'             => array( 'bytes=-3', array( 'start' => 7, 'end' => 9 ) ),
			'clamped end'        => array( 'bytes=8-99', array( 'start' => 8, 'end' => 9 ) ),
			'past eof'           => array( 'bytes=99-', 'unsatisfiable' ),
			'zero suffix'        => array( 'bytes=-0', 'unsatisfiable' ),
			'last before first'  => array( 'bytes=5-2', null ),
			'multi range'        => array( 'bytes=0-1,3-4', null ),
			'non bytes unit'     => array( 'items=0-1', null ),
			'empty range'        => array( 'bytes=-', null ),
			'garbage'            => array( 'not-a-range', null ),
			'absent'             => array( '', null ),
		);
	}

	/** A listed tag, a weak tag, or `*` all match; anything else does not. */
	public function test_if_none_match_matches() {
		$this->assertTrue( ExeLearning_Asset_Response::if_none_match_matches( '"abc"', 'abc' ) );
		$this->assertTrue( ExeLearning_Asset_Response::if_none_match_matches( 'W/"abc"', 'abc' ) );
		$this->assertTrue( ExeLearning_Asset_Response::if_none_match_matches( '"zzz", "abc"', 'abc' ) );
		$this->assertTrue( ExeLearning_Asset_Response::if_none_match_matches( '*', 'abc' ) );
		$this->assertFalse( ExeLearning_Asset_Response::if_none_match_matches( '"zzz"', 'abc' ) );
		$this->assertFalse( ExeLearning_Asset_Response::if_none_match_matches( '"a,*,b"', 'abc' ) );
		$this->assertFalse( ExeLearning_Asset_Response::if_none_match_matches( '', 'abc' ) );
	}

	/** Unsafe archives, metadata access, and cross-owner updates are rejected. */
	public function test_security_boundaries() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$bad   = $store->replace( 7, 42, $this->zip( array( '../index.html' => 'escape' ) ) );
		$this->assertWPError( $bad );

		$missing = $store->replace( 7, 42, $this->zip( array( 'other.html' => 'missing' ) ) );
		$this->assertWPError( $missing );

		$id = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'ok' ) ) );
		$this->assertNull( $store->get( $id, '%2e%2e/index.html' ) );
		$this->assertNull( $store->get( $id, '.metadata.json' ) );
		$this->assertWPError( $store->replace( 8, 42, $this->zip( array( 'index.html' => 'no' ) ), $id ) );
		$this->assertWPError( $store->delete( 7, 99, $id ) );
	}

	/** A rejected update must leave the published snapshot intact. */
	public function test_conflicting_names_preserve_the_snapshot() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$id    = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'ok' ) ) );
		$bad   = $this->zip( array( 'index.html' => 'updated', 'INDEX.html' => 'alias' ) );
		$error = $store->replace( 7, 42, $bad, $id );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_preview_path', $error->get_error_code() );
		$this->assertSame( 'ok', file_get_contents( $store->get( $id, 'index.html' )['path'] ) );
	}

	/** A rejected upload leaves an older question-mark filename readable on Unix. */
	public function test_question_marks_are_read_only() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$id    = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'ok' ) ) );
		if ( '/' === DIRECTORY_SEPARATOR ) {
			file_put_contents( dirname( $store->get( $id, 'index.html' )['path'] ) . '/what?.txt', 'old' );
		}

		$zip   = $this->zip( array( 'index.html' => 'new', 'what?.txt' => 'new' ) );
		$error = $store->replace( 7, 42, $zip, $id );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_preview_path', $error->get_error_code() );
		$this->assertSame( 'ok', file_get_contents( $store->get( $id, 'index.html' )['path'] ) );
		if ( '/' === DIRECTORY_SEPARATOR ) {
			$file = $store->get( $id, 'what%3F.txt' );
			$this->assertNotNull( $file );
			$this->assertSame( 'old', file_get_contents( $file['path'] ) );
			$this->assertNull( $store->get( $id, 'what.txt' ) );
		}
	}

	/** Reject unsafe entries before writing any package files. */
	public function test_reserved_names_and_links_cannot_be_extracted() {
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		foreach ( array( '.METADATA.json', '.accessed', 'nested/file.php', 'name. ', 'sub//file', 'C:/clip' ) as $entry ) {
			$result = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'ok', $entry => 'test' ) ) );
			$this->assertWPError( $result );
			$this->assertSame( 'invalid_preview_path', $result->get_error_code(), $entry );
		}
		$path = $this->zip( array( 'index.html' => 'ok', 'link' => 'index.html' ) );
		$zip  = new ZipArchive();
		$this->assertTrue( $zip->open( $path ) );
		$this->assertTrue( $zip->setExternalAttributesName( 'link', ZipArchive::OPSYS_UNIX, 0120777 << 16 ) );
		$zip->close();
		$this->assertWPError( $store->replace( 7, 42, $path ) );
	}

	/** Snapshot limits are configurable and default to the upload extractor's. */
	public function test_size_limits_are_configurable() {
		// Default: aligned with `exelearning_max_extract_bytes` (1 GB / 10000 files),
		// so a package WordPress accepted on upload is also previewable.
		$this->assertSame( 1073741824, ExeLearning_Preview_Snapshot_Store::max_bytes() );
		$this->assertSame( 10000, ExeLearning_Preview_Snapshot_Store::max_files() );

		$bytes = static function () {
			return 256;
		};
		$files = static function () {
			return 1;
		};
		add_filter( 'exelearning_preview_max_bytes', $bytes );
		add_filter( 'exelearning_preview_max_files', $files );
		$this->assertSame( 256, ExeLearning_Preview_Snapshot_Store::max_bytes() );
		$this->assertSame( 1, ExeLearning_Preview_Snapshot_Store::max_files() );

		// The lowered limits must actually be enforced.
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$too_many = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'a', 'b.html' => 'b' ) ) );
		$this->assertWPError( $too_many );
		$this->assertSame( 'preview_too_large', $too_many->get_error_code() );

		remove_filter( 'exelearning_preview_max_files', $files );
		$too_big = $store->replace( 7, 42, $this->zip( array( 'index.html' => str_repeat( 'x', 512 ) ) ) );
		$this->assertWPError( $too_big );
		$this->assertSame( 'preview_too_large', $too_big->get_error_code() );
		remove_filter( 'exelearning_preview_max_bytes', $bytes );
	}

	/** Implicit parent folders count against the site's limit just like listed directories. */
	public function test_implicit_folders_count_towards_the_limit() {
		$limit = static function () {
			return 2;
		};
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root );
		$zip   = $this->zip( array( 'index.html' => 'ok', 'media/clip.mp4' => 'data' ) );
		add_filter( 'exelearning_preview_max_files', $limit );
		try {
			$error = $store->replace( 7, 42, $zip );
			$this->assertWPError( $error );
			$this->assertSame( 'preview_too_large', $error->get_error_code() );
		} finally {
			remove_filter( 'exelearning_preview_max_files', $limit );
		}
	}

	/** A non-positive override cannot switch the zip-bomb guard off. */
	public function test_non_positive_limits_fall_back_to_defaults() {
		$zero = static function () {
			return 0;
		};
		$negative = static function () {
			return -1;
		};
		add_filter( 'exelearning_preview_max_bytes', $zero );
		add_filter( 'exelearning_preview_max_files', $negative );
		$this->assertSame( 1073741824, ExeLearning_Preview_Snapshot_Store::max_bytes() );
		$this->assertSame( 10000, ExeLearning_Preview_Snapshot_Store::max_files() );
		remove_filter( 'exelearning_preview_max_bytes', $zero );
		remove_filter( 'exelearning_preview_max_files', $negative );
	}

	/** Readers extend only their own preview. The next upload collects idle ones. */
	public function test_sweeping_keeps_active_sessions() {
		$now   = 1000;
		$store = new ExeLearning_Preview_Snapshot_Store(
			$this->root,
			static function () use ( &$now ) {
				return $now;
			}
		);
		$zip   = $this->zip( array( 'index.html' => 'ok' ) );
		$one   = $store->replace( 7, 42, $zip );
		$two   = $store->replace( 7, 42, $zip );
		$this->assertTrue( wp_is_uuid( $one, 4 ) );
		$this->assertNotSame( $one, $two );
		$now = 2000;
		$this->assertNotNull( $store->get( $one, 'index.html' ) );
		$now = 2801;
		$store->replace( 7, 42, $zip );
		$this->assertDirectoryDoesNotExist( trailingslashit( $this->root ) . $two );
		$this->assertNotNull( $store->get( $one, 'index.html' ) );
	}

	/** A read cannot revive an expired preview. */
	public function test_expiry() {
		$now   = 1000;
		$clock = static function () use ( &$now ) {
			return $now;
		};
		$store = new ExeLearning_Preview_Snapshot_Store( $this->root, $clock );
		$id    = $store->replace( 7, 42, $this->zip( array( 'index.html' => 'ok' ) ) );
		$now   = 2801;
		$this->assertNull( $store->get( $id, 'index.html' ) );
		$this->assertDirectoryDoesNotExist( trailingslashit( $this->root ) . $id );
	}

	/** The REST contract registers public serving and protected management routes. */
	public function test_routes_and_management_permission() {
		$proxy = new ExeLearning_Preview_Proxy( new ExeLearning_Preview_Snapshot_Store( $this->root ) );
		$this->assertStringContainsString( 'allow-downloads', ExeLearning_Preview_Proxy::SANDBOX_CSP );
		$this->assertStringContainsString( 'allow-presentation', ExeLearning_Preview_Proxy::SANDBOX_CSP );
		$this->assertStringContainsString( "frame-src 'self';", ExeLearning_Preview_Proxy::SANDBOX_CSP );
		// fflate compresses the package's .elpx rebuild in blob: workers; without
		// worker-src the child-src fallback blocks them.
		$this->assertStringContainsString( "worker-src 'self' blob:", ExeLearning_Preview_Proxy::SANDBOX_CSP );
		$this->assertStringNotContainsString( 'allow-same-origin', ExeLearning_Preview_Proxy::SANDBOX_CSP );
		// The proxy registers its routes on rest_api_init (wired in its
		// constructor); fire the action so registration happens in the correct
		// context instead of calling register_routes() directly.
		do_action( 'rest_api_init' );
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/exelearning/v1/preview-session/(?P<attachmentId>\d+)', $routes );
		$this->assertArrayHasKey(
			'/exelearning/v1/preview/(?P<previewId>' . ExeLearning_Preview_Proxy::PREVIEW_ID_PATTERN . ')(?:/(?P<file>.*))?',
			$routes
		);

		$attachment_id = self::factory()->attachment->create_object( 'image.jpg', 0, array( 'post_author' => 1 ) );
		$request       = new WP_REST_Request();
		$request->set_param( 'attachmentId', $attachment_id );
		wp_set_current_user( 0 );
		$this->assertFalse( $proxy->can_manage_preview( $request ) );
	}

	/**
	 * Create a ZIP fixture.
	 *
	 * @param array<string,string> $files Archive contents.
	 * @return string ZIP path.
	 */
	private function zip( $files ) {
		$path = tempnam( get_temp_dir(), 'exe-preview-' );
		$zip  = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $files as $name => $content ) {
			$this->assertTrue( $zip->addFromString( $name, $content ) );
		}
		$zip->close();
		$this->zip_files[] = $path;
		return $path;
	}

	/** @param string $path Directory path. */
	private function remove_tree( $path ) {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( new FilesystemIterator( $path ) as $entry ) {
			$entry->isDir() ? $this->remove_tree( $entry->getPathname() ) : @unlink( $entry->getPathname() );
		}
		@rmdir( $path );
	}
}
