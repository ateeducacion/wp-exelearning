<?php
/**
 * Tests for ExeLearning_Elp_File_Service validate_elp_file method.
 *
 * @package Exelearning
 */

/**
 * Class ElpFileServiceTest.
 *
 * @covers ExeLearning_Elp_File_Service
 */
class ElpFileServiceTest extends WP_UnitTestCase {

	/**
	 * Test instance.
	 *
	 * @var ExeLearning_Elp_File_Service
	 */
	private $service;

	/** @var string Directory holding temporary streaming fixtures. */
	private $stream_dir;

	/** Remove the archive and all extracted files even after a failed assertion. */
	public function tear_down() {
		if ( $this->stream_dir ) {
			ExeLearning_Filesystem::recursive_delete( $this->stream_dir );
		}
		parent::tear_down();
	}

	/** Stream a compressed asset larger than the allowed increase in PHP memory. */
	public function test_extract_streams_large_entries() {
		$this->stream_dir = trailingslashit( get_temp_dir() ) . 'exe-stream-' . wp_generate_uuid4();
		wp_mkdir_p( $this->stream_dir );
		$source = $this->stream_dir . '/video.mp4';
		$target = $this->stream_dir . '/out/';
		$path   = $this->stream_dir . '/test.elpx';
		for ( $i = 0; $i < 16; ++$i ) {
			file_put_contents( $source, str_repeat( chr( $i ), MB_IN_BYTES ), FILE_APPEND );
		}
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFile( $source, 'media/video.mp4' );
		$zip->addFromString( 'empty.txt', '' );
		$zip->close();

		$before = memory_get_peak_usage();
		$this->assertTrue( $this->service->extract( $path, $target ) );
		$this->assertLessThan( 8 * MB_IN_BYTES, memory_get_peak_usage() - $before );
		$this->assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $target . 'media/video.mp4' ) );
		$this->assertSame( 0, filesize( $target . 'empty.txt' ) );
	}

	/** Copy no more than an entry declares: the size limit counts the declared sizes. */
	public function test_extract_stops_at_the_size_an_entry_declares() {
		$this->stream_dir = trailingslashit( get_temp_dir() ) . 'exe-stream-' . wp_generate_uuid4();
		wp_mkdir_p( $this->stream_dir );
		$path = $this->stream_dir . '/test.elpx';
		$size = 1234567;
		$zip  = new ZipArchive();
		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFromString( 'video.mp4', str_repeat( 'a', $size ) );
		$zip->close();
		// Declare 10 bytes in both headers.
		file_put_contents( $path, str_replace( pack( 'V', $size ), pack( 'V', 10 ), file_get_contents( $path ) ) );

		$result = $this->service->extract( $path, $this->stream_dir . '/out/' );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'elp_write_failed', $result->get_error_code() );
		$this->assertLessThanOrEqual( 11, filesize( $this->stream_dir . '/out/video.mp4' ) );
	}

	/** Sizes that only a crafted entry declares, on a site that has lifted the limit. */
	public function provide_crafted_sizes() {
		return array(
			// It would offset the size of the other entries.
			'negative' => array( 'a/', -1, 'elp_too_large' ),
			'largest'  => array( 'ab', PHP_INT_MAX, 'elp_write_failed' ),
		);
	}

	/** @dataProvider provide_crafted_sizes */
	public function test_extract_refuses_crafted_sizes( $name, $size, $error ) {
		$this->stream_dir = trailingslashit( get_temp_dir() ) . 'exe-stream-' . wp_generate_uuid4();
		wp_mkdir_p( $this->stream_dir );
		$path   = $this->stream_dir . '/test.elpx';
		$extra  = pack( 'vvPP', 1, 16, $size, 2 ); // ZIP64 field: declared size and packed size.
		$header = pack( 'vvvvvVVVvv', 45, 0, 8, 0, 33, 0, 0xFFFFFFFF, 0xFFFFFFFF, 2, strlen( $extra ) );
		$entry  = "PK\x03\x04" . $header . $name . $extra . gzdeflate( '' );
		$index  = "PK\x01\x02" . pack( 'v', 45 ) . $header . pack( 'vvvVV', 0, 0, 0, 0, 0 ) . $name . $extra;
		$end    = "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, 1, 1, strlen( $index ), strlen( $entry ), 0 );
		file_put_contents( $path, $entry . $index . $end );
		add_filter( 'exelearning_max_extract_bytes', fn() => PHP_INT_MAX );

		$result = $this->service->extract( $path, $this->stream_dir . '/out/' );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( $error, $result->get_error_code() );
	}

	/**
	 * Test fixture path for v3 ELP.
	 *
	 * @var string
	 */
	private static $test_elp_v3;

	/**
	 * Test fixture path for v2 ELP.
	 *
	 * @var string
	 */
	private static $test_elp_v2;

	/**
	 * Set up class fixtures.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$test_elp_v3 = wp_tempnam( 'test_v3.elpx' );
		self::$test_elp_v2 = wp_tempnam( 'test_v2.elpx' );

		self::create_test_elp_v3( self::$test_elp_v3 );
		self::create_test_elp_v2( self::$test_elp_v2 );
	}

	/**
	 * Tear down class fixtures.
	 */
	public static function tear_down_after_class() {
		parent::tear_down_after_class();
		if ( file_exists( self::$test_elp_v3 ) ) {
			wp_delete_file( self::$test_elp_v3 );
		}
		if ( file_exists( self::$test_elp_v2 ) ) {
			wp_delete_file( self::$test_elp_v2 );
		}
	}

	/**
	 * Create a valid v3 ELP test file.
	 *
	 * @param string $path File path.
	 */
	private static function create_test_elp_v3( $path ) {
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		$content_xml = '<?xml version="1.0" encoding="UTF-8"?>
<ode>
	<odeProperties>
		<odeProperty>
			<key>pp_title</key>
			<value>Test V3 Title</value>
		</odeProperty>
		<odeProperty>
			<key>pp_description</key>
			<value>Test V3 Description</value>
		</odeProperty>
		<odeProperty>
			<key>pp_author</key>
			<value>Test Author</value>
		</odeProperty>
	</odeProperties>
</ode>';

		$zip->addFromString( 'content.xml', $content_xml );
		$zip->addFromString( 'index.html', '<html><body>Test v3</body></html>' );
		$zip->close();
	}

	/**
	 * Create a valid v2 ELP test file.
	 *
	 * @param string $path File path.
	 */
	private static function create_test_elp_v2( $path ) {
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		$content_xml = '<?xml version="1.0" encoding="UTF-8"?>
<pickle>
	<dictionary>
		<string role="key" value="_title"/>
		<unicode value="Test V2 Title"/>
		<string role="key" value="_description"/>
		<unicode value="Test V2 Description"/>
		<string role="key" value="_author"/>
		<unicode value="Test V2 Author"/>
		<string role="key" value="license"/>
		<unicode value="GPL"/>
		<string role="key" value="_lang"/>
		<unicode value="es"/>
	</dictionary>
</pickle>';

		$zip->addFromString( 'contentv3.xml', $content_xml );
		$zip->close();
	}

	/**
	 * Set up test fixtures.
	 */
	public function set_up() {
		parent::set_up();
		$this->service = new ExeLearning_Elp_File_Service();
	}

	/**
	 * Test service class can be instantiated.
	 */
	public function test_service_instantiation() {
		$this->assertInstanceOf( ExeLearning_Elp_File_Service::class, $this->service );
	}

	/**
	 * Test validate_elp_file returns error for non-existent file.
	 */
	public function test_validate_elp_file_nonexistent() {
		$result = $this->service->validate_elp_file( '/nonexistent/path/file.elpx' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_not_found', $result->get_error_code() );
	}

	/**
	 * Test validate_elp_file returns error for invalid file.
	 */
	public function test_validate_elp_file_invalid() {
		$temp_file = wp_tempnam( 'invalid.elpx' );
		file_put_contents( $temp_file, 'not a valid elp file' );

		$result = $this->service->validate_elp_file( $temp_file );

		$this->assertInstanceOf( WP_Error::class, $result );

		wp_delete_file( $temp_file );
	}

	/**
	 * Test validate_elp_file with invalid zip file.
	 */
	public function test_validate_elp_file_invalid_zip() {
		$temp_file = wp_tempnam( 'notazip.elpx' );
		file_put_contents( $temp_file, 'PK' . str_repeat( 'x', 100 ) );

		$result = $this->service->validate_elp_file( $temp_file );

		$this->assertInstanceOf( WP_Error::class, $result );

		wp_delete_file( $temp_file );
	}

	/**
	 * Test validate_elp_file with valid v3 file returns valid status.
	 */
	public function test_validate_elp_file_v3_valid_status() {
		$result = $this->service->validate_elp_file( self::$test_elp_v3 );

		$this->assertIsArray( $result );
		$this->assertEquals( 'valid', $result['status'] );
		$this->assertEquals( 3, $result['version'] );
	}

	/**
	 * Test validate_elp_file with v3 file returns data array.
	 */
	public function test_validate_elp_file_v3_returns_data() {
		$result = $this->service->validate_elp_file( self::$test_elp_v3 );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'data', $result );
		$this->assertIsArray( $result['data'] );
	}

	/**
	 * Test validate_elp_file rejects v2 file.
	 */
	public function test_validate_elp_file_v2_rejected() {
		$result = $this->service->validate_elp_file( self::$test_elp_v2 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_v2_not_supported', $result->get_error_code() );
	}

	/**
	 * Test validate_elp_file method exists.
	 */
	public function test_validate_elp_file_method_exists() {
		$this->assertTrue( method_exists( $this->service, 'validate_elp_file' ) );
	}

	/**
	 * Test validate_elp_file error message for invalid file.
	 */
	public function test_validate_elp_file_error_message() {
		$result = $this->service->validate_elp_file( '/nonexistent/file.elpx' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertNotEmpty( $result->get_error_message() );
	}

	/**
	 * Test validate_elp_file with empty path.
	 */
	public function test_validate_elp_file_empty_path() {
		$result = $this->service->validate_elp_file( '' );

		$this->assertInstanceOf( WP_Error::class, $result );
	}

	/**
	 * Test validate_elp_file returns error when XML content cannot be read from ZIP.
	 *
	 * This test uses a partial mock of the service to inject a mock ZipArchive.
	 */
	public function test_validate_elp_file_read_failed() {
		// Mock ZipArchive to return false on getFromName.
		$zip_mock = $this->getMockBuilder( 'ZipArchive' )
			->onlyMethods( array( 'open', 'locateName', 'statName', 'getFromName', 'close' ) )
			->getMock();

		$zip_mock->expects( $this->once() )
			->method( 'open' )
			->willReturn( true );

		$zip_mock->expects( $this->once() )
			->method( 'locateName' )
			->with( 'content.xml' )
			->willReturn( 0 ); // Found.

		$zip_mock->method( 'statName' )->willReturn( array( 'size' => 1 ) );

		$zip_mock->expects( $this->once() )
			->method( 'getFromName' )
			->with( 'content.xml' )
			->willReturn( false ); // Simulate read failure.

		$zip_mock->expects( $this->once() )
			->method( 'close' )
			->willReturn( true );

		// Partially mock the service to return our mock ZipArchive.
		$service_mock = $this->getMockBuilder( ExeLearning_Elp_File_Service::class )
			->onlyMethods( array( 'get_zip_instance' ) )
			->getMock();

		$service_mock->expects( $this->once() )
			->method( 'get_zip_instance' )
			->willReturn( $zip_mock );

		// The file has to exist and not be empty.
		$temp_file = wp_tempnam( 'test.elpx' );
		$zip       = new ZipArchive();
		$zip->open( $temp_file, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'dummy.txt', 'dummy' );
		$zip->close();

		$result = $service_mock->validate_elp_file( $temp_file );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_read_failed', $result->get_error_code() );

		wp_delete_file( $temp_file );
	}

	/**
	 * Test is_unsafe_zip_entry flags traversal, absolute paths and stream wrappers.
	 *
	 * @dataProvider provide_unsafe_entries
	 *
	 * @param string $name     Archive entry name.
	 * @param bool   $expected Whether it should be flagged unsafe.
	 */
	public function test_is_unsafe_zip_entry( $name, $expected ) {
		$this->assertSame( $expected, ExeLearning_Elp_File_Service::is_unsafe_zip_entry( $name ) );
	}

	/**
	 * Data provider for unsafe/safe archive entries.
	 *
	 * @return array[]
	 */
	public function provide_unsafe_entries() {
		return array(
			'normal file'        => array( 'index.html', false ),
			'nested file'        => array( 'assets/css/style.css', false ),
			'directory'          => array( 'assets/', false ),
			'parent traversal'   => array( '../evil.php', true ),
			'nested traversal'   => array( 'a/../../evil.php', true ),
			'absolute path'      => array( '/etc/passwd', true ),
			'backslash path'     => array( '..\\evil.php', true ),
			'stream wrapper'     => array( 'phar://evil', true ),
			'empty'              => array( '', true ),
			'20 folders'         => array( str_repeat( 'a/', 20 ) . 'index.html', false ),
			'21 folders'         => array( str_repeat( 'a/', 21 ) . 'index.html', true ),
		);
	}

	/**
	 * Test the entry filters agree with the names of the shared corpus.
	 *
	 * The table is corpus/entry-names.json of https://github.com/ateeducacion/elpx-test-corpus, v0.6.1.
	 */
	public function test_entry_filters_agree_with_the_corpus() {
		$names = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/entry-names.json' ), true )['names'];
		$this->assertNotEmpty( $names );
		foreach ( $names as $n ) {
			$refused = ExeLearning_Elp_File_Service::is_unsafe_zip_entry( $n['name'] )
				|| ExeLearning_Elp_File_Service::is_forbidden_archive_entry( $n['name'] );
			$this->assertSame( null !== $n['refuse'], $refused, wp_json_encode( $n ) );
		}
	}

	/**
	 * Test extract() rejects a zip-slip (path traversal) archive.
	 */
	public function test_extract_rejects_zip_slip() {
		$zip_path = wp_tempnam( 'slip.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', '<ode></ode>' );
		$zip->addFromString( '../../evil.php', '<?php echo "pwned"; ?>' );
		$zip->close();

		$dest   = trailingslashit( get_temp_dir() ) . 'exe-slip-' . uniqid() . '/';
		$result = $this->service->extract( $zip_path, $dest );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_unsafe_entry', $result->get_error_code() );
		$this->assertSame( __( 'Refused unsafe archive entry during extraction.', 'exelearning' ), $result->get_error_message() );

		// The traversal target must not have been written outside the destination.
		$this->assertFileDoesNotExist( dirname( rtrim( $dest, '/' ), 2 ) . '/evil.php' );

		wp_delete_file( $zip_path );
	}

	/**
	 * Test extract() rejects an archive with an absolute-path entry.
	 */
	public function test_extract_rejects_absolute_path_entry() {
		$zip_path = wp_tempnam( 'abs.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', '<ode></ode>' );
		$zip->addFromString( '/tmp/exe-abs-evil.txt', 'evil' );
		$zip->close();

		$dest   = trailingslashit( get_temp_dir() ) . 'exe-abs-' . uniqid() . '/';
		$result = $this->service->extract( $zip_path, $dest );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_unsafe_entry', $result->get_error_code() );

		wp_delete_file( $zip_path );
	}

	/**
	 * Test extract() writes a valid archive's files inside the destination.
	 */
	public function test_extract_valid_archive() {
		$dest   = trailingslashit( get_temp_dir() ) . 'exe-ok-' . uniqid() . '/';
		$result = $this->service->extract( self::$test_elp_v3, $dest );

		$this->assertTrue( $result );
		$this->assertFileExists( $dest . 'index.html' );
		$this->assertFileExists( $dest . 'content.xml' );
	}

	/**
	 * Test extract() enforces the file-count cap (zip-bomb guard).
	 */
	public function test_extract_enforces_file_count_cap() {
		$cap = function () {
			return 2;
		};
		add_filter( 'exelearning_max_extract_files', $cap );

		$zip_path = wp_tempnam( 'many.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		for ( $i = 0; $i < 5; $i++ ) {
			$zip->addFromString( "file{$i}.txt", 'x' );
		}
		$zip->close();

		$dest   = trailingslashit( get_temp_dir() ) . 'exe-many-' . uniqid() . '/';
		$result = $this->service->extract( $zip_path, $dest );

		remove_filter( 'exelearning_max_extract_files', $cap );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_too_many_files', $result->get_error_code() );

		wp_delete_file( $zip_path );
	}

	/**
	 * Test metadata values from content.xml are sanitized (no active markup),
	 * since they are later surfaced unescaped in admin JS / post meta.
	 */
	public function test_metadata_values_are_sanitized() {
		$zip_path = wp_tempnam( 'mal.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString(
			'content.xml',
			'<?xml version="1.0" encoding="UTF-8"?><ode><odeProperties>'
			. '<odeProperty><key>pp_title</key><value>T&lt;script&gt;alert(1)&lt;/script&gt;</value></odeProperty>'
			. '<odeProperty><key>license</key><value>L&lt;img src=x onerror=alert(1)&gt;</value></odeProperty>'
			. '</odeProperties></ode>'
		);
		$zip->close();

		$result = $this->service->validate_elp_file( $zip_path );

		$this->assertIsArray( $result );
		$this->assertStringNotContainsString( '<', $this->service->get_title() );
		$this->assertStringNotContainsString( '<', $this->service->get_license() );

		wp_delete_file( $zip_path );
	}

	/**
	 * Test is_forbidden_archive_entry flags server config and executable entries.
	 *
	 * @dataProvider provide_forbidden_entries
	 *
	 * @param string $name     Archive entry name.
	 * @param bool   $expected Whether it should be flagged forbidden.
	 */
	public function test_is_forbidden_archive_entry( $name, $expected ) {
		$this->assertSame( $expected, ExeLearning_Elp_File_Service::is_forbidden_archive_entry( $name ) );
	}

	/**
	 * Data provider for forbidden/allowed archive entries.
	 *
	 * @return array[]
	 */
	public function provide_forbidden_entries() {
		return array(
			// Forbidden server-configuration files.
			'htaccess'           => array( '.htaccess', true ),
			'htaccess uppercase' => array( '.HTACCESS', true ),
			'nested htaccess'    => array( 'folder/.htaccess', true ),
			'htpasswd'           => array( '.htpasswd', true ),
			'user ini'           => array( '.user.ini', true ),
			'nested user ini'    => array( 'assets/.user.ini', true ),
			'php ini'            => array( 'php.ini', true ),
			'web config'         => array( 'web.config', true ),
			// Forbidden server-executable extensions (case-insensitive).
			'php script'         => array( 'shell.php', true ),
			'phtml uppercase'    => array( 'assets/shell.PHTML', true ),
			'phar payload'       => array( 'assets/payload.phar', true ),
			'cgi script'         => array( 'assets/run.cgi', true ),
			// Extension smuggling: PHP family in any position, trailing dot/space.
			'php double ext'     => array( 'shell.php.txt', true ),
			'php mid ext upper'  => array( 'assets/x.PHP.png', true ),
			'php trailing dot'   => array( 'file.php.', true ),
			'php trailing space' => array( 'file.php ', true ),
			'php backslash dir'  => array( 'folder\\shell.PHP', true ),
			// On Windows this suffix names the file itself.
			'php stream'         => array( 'shell.php::$DATA', true ),
			'htaccess stream'    => array( '.htaccess::$DATA', true ),
			'php stream and dot' => array( 'shell.php.::$DATA', true ),
			'php trailing colon' => array( 'shell.php:', true ),
			'php5 ini'           => array( 'php5.ini', true ),
			'php after a colon'  => array( 'a/x:shell.php', true ),
			'cgi after a colon'  => array( 'a/b c:run.cgi', true ),
			'shtm page'          => array( 'page.shtm', true ),
			'stm before pdf'     => array( 'assets/datasheet.stm.pdf', false ),
			'pht script'         => array( 'assets/shell.pht', true ),
			'ashx handler'       => array( 'assets/run.ashx', true ),
			'asmx service'       => array( 'assets/run.asmx', true ),
			'fcgi script'        => array( 'assets/run.fcgi', true ),
			'stm include'        => array( 'assets/run.stm', true ),
			'long chinese name'  => array( 'a/' . str_repeat( '微', 251 ) . '.png', false ),
			'code before colon'  => array( 'assets/main.py: bucles.png', false ),
			'cshtml page'        => array( 'assets/run.cshtml', true ),
			'colon in a name'    => array( 'assets/10:30.png', false ),
			'colon before php'   => array( 'assets/Tema 1: PHP.pdf', false ),
			// eXeLearning names each page after its title.
			'page titled php'    => array( 'html/php.html', false ),
			'page titled stm'    => array( 'html/stm.html', false ),
			// Safe eXeLearning-like assets.
			'content xml'        => array( 'content.xml', false ),
			'index html'         => array( 'index.html', false ),
			'app js'             => array( 'assets/app.js', false ),
			'style css'          => array( 'assets/style.css', false ),
			'image svg'          => array( 'assets/image.svg', false ),
			'readme txt'         => array( 'assets/readme.txt', false ),
			// Regression guards: PHP-family-only policy must not over-block these.
			'polish png'         => array( 'flags/pl.png', false ),
			'python svg'         => array( 'icons/py.svg', false ),
			'cgi double ext'     => array( 'assets/shell.cgi.txt', false ),
			'minified js'        => array( 'assets/jquery.min.js', false ),
		);
	}

	/**
	 * Test extract() rejects an archive containing a forbidden server-config entry.
	 *
	 * Uses inert text contents only; no executable code is included.
	 */
	public function test_extract_rejects_forbidden_entry() {
		$zip_path = wp_tempnam( 'forbidden.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', '<ode></ode>' );
		$zip->addFromString( 'index.html', '<html><body>ok</body></html>' );
		$zip->addFromString( '.htaccess', "AddType application/x-httpd-php .txt\n" );
		$zip->addFromString( 'payload.txt', 'inert text payload' );
		$zip->close();

		$dest   = trailingslashit( get_temp_dir() ) . 'exe-forbidden-' . uniqid() . '/';
		$result = $this->service->extract( $zip_path, $dest );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_forbidden_entry', $result->get_error_code() );

		// The forbidden entry and its companion payload must not be left behind.
		$this->assertFileDoesNotExist( $dest . '.htaccess' );
		$this->assertFileDoesNotExist( $dest . 'payload.txt' );
		// Atomic rejection: even the benign entries listed before the forbidden
		// one must not have been written (validate-then-write two-pass).
		$this->assertFileDoesNotExist( $dest . 'content.xml' );
		$this->assertFileDoesNotExist( $dest . 'index.html' );

		wp_delete_file( $zip_path );
	}

	/**
	 * Test extract() rejects an archive containing a server-executable entry.
	 *
	 * The entry is named like a PHP script but holds inert text only; no
	 * executable code is included in the fixture.
	 */
	public function test_extract_rejects_executable_entry() {
		$zip_path = wp_tempnam( 'exec.elpx' );
		$zip      = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', '<ode></ode>' );
		$zip->addFromString( 'index.html', '<html><body>ok</body></html>' );
		$zip->addFromString( 'payload.php', 'inert placeholder text' );
		$zip->close();

		$dest   = trailingslashit( get_temp_dir() ) . 'exe-exec-' . uniqid() . '/';
		$result = $this->service->extract( $zip_path, $dest );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'elp_forbidden_entry', $result->get_error_code() );
		$this->assertFileDoesNotExist( $dest . 'payload.php' );
		// Atomic rejection: benign entries listed before the forbidden one are
		// not written either.
		$this->assertFileDoesNotExist( $dest . 'content.xml' );
		$this->assertFileDoesNotExist( $dest . 'index.html' );

		wp_delete_file( $zip_path );
	}

	/**
	 * The uncompressed-size guard rejects an archive that would expand beyond
	 * the configured budget, before anything is written to disk.
	 */
	public function test_extract_refuses_an_archive_over_the_size_budget() {
		$destination = wp_tempnam( 'elp-too-large' );
		wp_delete_file( $destination );

		add_filter( 'exelearning_max_extract_bytes', '__return_zero' );
		$result = $this->service->extract( self::$test_elp_v3, trailingslashit( $destination ) );
		remove_filter( 'exelearning_max_extract_bytes', '__return_zero' );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'elp_too_large', $result->get_error_code() );
		$this->assertSame( array(), glob( trailingslashit( $destination ) . '*' ) );

		ExeLearning_Filesystem::recursive_delete( $destination );
	}

	/**
	 * The sizes an archive declares may add up to the budget, and a negative
	 * one is refused instead of making room for the others.
	 *
	 * @dataProvider provide_declared_sizes
	 *
	 * @param int[] $sizes    Declared sizes by entry name.
	 * @param bool  $accepted Whether the archive fits in 10 bytes.
	 */
	public function test_extract_adds_up_the_declared_sizes( array $sizes, $accepted ) {
		// ZipArchive cannot write a negative size, so the ZIP is built by hand,
		// with the sizes in ZIP64 fields.
		$body  = '';
		$index = '';
		foreach ( $sizes as $name => $size ) {
			$contents = str_repeat( 'x', max( 0, $size ) );
			$extra    = pack( 'vvPP', 1, 16, $size, strlen( $contents ) );
			$header   = pack( 'vvvvvVVVvv', 45, 0, 0, 0, 33, crc32( $contents ), 0xFFFFFFFF, 0xFFFFFFFF, strlen( $name ), strlen( $extra ) );
			$index   .= "PK\x01\x02" . pack( 'v', 45 ) . $header . pack( 'vvvVV', 0, 0, 0, 0, strlen( $body ) ) . $name . $extra;
			$body    .= "PK\x03\x04" . $header . $name . $extra . $contents;
		}
		$archive = wp_tempnam( 'sizes.elpx' );
		file_put_contents( $archive, $body . $index . "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, count( $sizes ), count( $sizes ), strlen( $index ), strlen( $body ), 0 ) ); // phpcs:ignore
		$destination = wp_tempnam( 'elp-sizes' );
		wp_delete_file( $destination );
		$budget = static function () {
			return 10;
		};

		add_filter( 'exelearning_max_extract_bytes', $budget );
		$result = $this->service->extract( $archive, $destination );
		remove_filter( 'exelearning_max_extract_bytes', $budget );
		$written = array_map( 'basename', glob( $destination . '/*' ) );
		wp_delete_file( $archive );
		ExeLearning_Filesystem::recursive_delete( $destination );

		if ( $accepted ) {
			$this->assertTrue( $result );
			$this->assertSame( array( 'a', 'b.txt', 'c.txt' ), $written );
			return;
		}
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'elp_too_large', $result->get_error_code() );
		$this->assertSame( array(), $written );
	}

	/**
	 * Declared sizes, for a budget of 10 bytes.
	 *
	 * @return array[]
	 */
	public function provide_declared_sizes() {
		return array(
			'the whole budget' => array( array( 'a/' => 0, 'b.txt' => 4, 'c.txt' => 6 ), true ),
			'one byte more'    => array( array( 'a/' => 0, 'b.txt' => 5, 'c.txt' => 6 ), false ),
			'a negative size'  => array( array( 'a/' => -1, 'b.txt' => 5, 'c.txt' => 6 ), false ),
		);
	}

	/**
	 * A destination that cannot be created is reported instead of being
	 * silently skipped.
	 */
	public function test_extract_reports_a_destination_it_cannot_create() {
		// A regular file cannot have children, so mkdir below it always fails.
		$blocker = wp_tempnam( 'elp-blocker' );

		$result = $this->service->extract( self::$test_elp_v3, $blocker . '/dest/' );

		wp_delete_file( $blocker );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'elp_mkdir_failed', $result->get_error_code() );
	}

	/**
	 * When a single entry cannot be written the whole extraction fails rather
	 * than leaving a partial package behind.
	 */
	public function test_extract_fails_when_an_entry_cannot_be_written() {
		$archive = wp_tempnam( 'nested.elpx' );
		wp_delete_file( $archive );
		$zip = new ZipArchive();
		$zip->open( $archive, ZipArchive::CREATE );
		$zip->addFromString( 'content.xml', '<ode></ode>' );
		$zip->addFromString( 'assets/style.css', 'body{}' );
		$zip->close();

		$destination = wp_tempnam( 'elp-dest' );
		wp_delete_file( $destination );
		wp_mkdir_p( $destination );
		// Occupy "assets" with a file so the directory entry cannot be created.
		file_put_contents( $destination . '/assets', 'in the way' ); // phpcs:ignore

		$result = $this->service->extract( $archive, trailingslashit( $destination ) );

		wp_delete_file( $archive );
		ExeLearning_Filesystem::recursive_delete( $destination );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'elp_mkdir_failed', $result->get_error_code() );
	}

	/**
	 * Directory entries are recreated as directories, without reading content.
	 */
	public function test_extract_entry_creates_directory_entries() {
		$destination = wp_tempnam( 'elp-dir-entry' );
		wp_delete_file( $destination );
		wp_mkdir_p( $destination );

		$method = new ReflectionMethod( ExeLearning_Elp_File_Service::class, 'extract_entry' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->service, new ZipArchive(), 0, 'media/', $destination, 0 );

		$this->assertTrue( $result );
		$this->assertDirectoryExists( $destination . '/media' );

		ExeLearning_Filesystem::recursive_delete( $destination );
	}

	/**
	 * A file whose ZIP header is broken is reported as unopenable rather than
	 * parsed as an empty project.
	 */
	public function test_parse_reports_an_unopenable_archive() {
		$path = wp_tempnam( 'corrupt.elpx' );
		// A valid ZIP magic number followed by garbage: sniffed as a ZIP, but
		// ZipArchive cannot read its central directory.
		file_put_contents( $path, "PK\x03\x04" . str_repeat( "\x00", 512 ) ); // phpcs:ignore

		$result = $this->service->parse( $path );

		wp_delete_file( $path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertContains( $result->get_error_code(), array( 'elp_open_failed', 'elp_not_zip' ) );
	}

	/**
	 * A small package with a Word document inside is accepted, although PHP takes
	 * the whole ZIP for a Word document or for unknown data.
	 *
	 * The package is valid/downloads of https://github.com/ateeducacion/elpx-test-corpus, v0.6.1.
	 */
	public function test_validate_accepts_a_package_with_office_documents() {
		$path = dirname( __DIR__ ) . '/fixtures/downloads.elpx';
		$this->assertNotSame( 'application/zip', mime_content_type( $path ), 'This file no longer tests anything.' );

		$result = $this->service->validate_elp_file( $path );

		$this->assertIsArray( $result );
		$this->assertSame( 'valid', $result['status'] );
	}

	/**
	 * A file of another type with a ZIP at its end is refused, although ZipArchive opens it.
	 * So is an empty one, which ZipArchive would delete.
	 */
	public function test_parse_refuses_what_does_not_start_as_a_zip() {
		$zip  = file_get_contents( dirname( __DIR__ ) . '/fixtures/downloads.elpx' );
		$path = wp_tempnam( 'image.elpx' );
		foreach ( array( 'GIF89a' . $zip, '' ) as $contents ) {
			file_put_contents( $path, $contents );

			$result = $this->service->parse( $path );

			clearstatcache();
			$this->assertFileExists( $path );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'elp_not_zip', $result->get_error_code() );
		}
		wp_delete_file( $path );
	}

	/**
	 * An OpenDocument file is also a ZIP with a content.xml, but not a package.
	 */
	public function test_parse_refuses_an_opendocument_file() {
		$path = wp_tempnam( 'notes.elpx' );
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'mimetype', 'application/vnd.oasis.opendocument.text' );
		$zip->addFromString( 'content.xml', '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"/>' );
		$zip->close();

		$result = $this->service->parse( $path );

		wp_delete_file( $path );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'elp_invalid', $result->get_error_code() );
	}
}
