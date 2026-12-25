<?php
/**
 * Tests for ExeLearning_Style_Package.
 *
 * Exercises the style-ZIP validation, extraction, parsing and metadata logic
 * extracted out of ExeLearning_Styles_Service.
 *
 * @package Exelearning
 */

/**
 * Class StylePackageTest.
 *
 * @covers ExeLearning_Style_Package
 */
class StylePackageTest extends WP_UnitTestCase {

	/**
	 * Default generous max ZIP size used in most tests.
	 *
	 * @var int
	 */
	const MAX = 20971520;

	/**
	 * Directories to clean up after each test.
	 *
	 * @var string[]
	 */
	private $temp_dirs = array();

	public function tear_down() {
		foreach ( $this->temp_dirs as $dir ) {
			if ( is_dir( $dir ) ) {
				ExeLearning_Filesystem::recursive_delete( $dir );
			}
		}
		parent::tear_down();
	}

	/* ---------------------------------------------------------------------
	 * validate()
	 * ------------------------------------------------------------------- */

	public function test_validate_missing_file() {
		$result = ExeLearning_Style_Package::validate( '/no/such/file.zip', self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_missing', $result->get_error_code() );
	}

	public function test_validate_empty_file() {
		$path = wp_tempnam( 'empty.zip' ); // wp_tempnam leaves a 0-byte file.
		$result = ExeLearning_Style_Package::validate( $path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_empty', $result->get_error_code() );
		wp_delete_file( $path );
	}

	public function test_validate_too_large() {
		$zip_path = $this->make_zip(
			array(
				'config.xml' => $this->sample_config_xml( 'acme' ),
				'style.css'  => 'body{}',
			)
		);
		// One byte apart, so that only the limit on the ZIP itself can refuse it.
		$size     = filesize( $zip_path );
		$accepted = ExeLearning_Style_Package::validate( $zip_path, $size );
		$refused  = ExeLearning_Style_Package::validate( $zip_path, $size - 1 );

		wp_delete_file( $zip_path );
		$this->assertIsArray( $accepted );
		$this->assertInstanceOf( 'WP_Error', $refused );
		$this->assertSame( 'zip_too_large', $refused->get_error_code() );
	}

	/**
	 * A small ZIP can unpack to far more than its own size, so what it unpacks
	 * to has its own limit: five times the allowed ZIP size.
	 */
	public function test_validate_limits_the_unpacked_size() {
		$max      = 2000;
		$config   = $this->sample_config_xml( 'acme' );
		$room     = 5 * $max - strlen( $config );
		$fits     = $this->make_zip( array( 'config.xml' => $config, 'style.css' => str_repeat( ' ', $room ) ) );
		$too_much = $this->make_zip( array( 'config.xml' => $config, 'style.css' => str_repeat( ' ', $room + 1 ) ) );

		$accepted = ExeLearning_Style_Package::validate( $fits, $max );
		$refused  = ExeLearning_Style_Package::validate( $too_much, $max );

		wp_delete_file( $fits );
		wp_delete_file( $too_much );
		$this->assertIsArray( $accepted );
		$this->assertInstanceOf( 'WP_Error', $refused );
		$this->assertSame( 'zip_too_large', $refused->get_error_code() );
	}

	/**
	 * A crafted entry can declare a negative size. It must not make room for the others.
	 */
	public function test_validate_refuses_a_negative_size() {
		$zip_path = wp_tempnam( 'negative.zip' );
		file_put_contents(
			$zip_path,
			$this->zip64(
				array(
					'config.xml' => array( $this->sample_config_xml( 'acme' ), null ),
					'readme.txt' => array( 'x', -100000 ),
					'style.css'  => array( str_repeat( ' ', 20000 ), null ),
				)
			)
		);

		$result = ExeLearning_Style_Package::validate( $zip_path, 2000 );

		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_too_large', $result->get_error_code() );
	}

	/** Parsing XML takes many times its size in memory, so a config.xml may weigh up to 64 KB. */
	public function test_validate_limits_the_size_of_config_xml() {
		$config   = str_pad( $this->sample_config_xml( 'acme' ), 64 * KB_IN_BYTES );
		$fits     = $this->make_zip( array( 'config.xml' => $config ) );
		$too_long = $this->make_zip( array( 'config.xml' => $config . ' ' ) );

		$accepted = ExeLearning_Style_Package::validate( $fits, MB_IN_BYTES );
		$refused  = ExeLearning_Style_Package::validate( $too_long, MB_IN_BYTES );

		wp_delete_file( $fits );
		wp_delete_file( $too_long );
		$this->assertIsArray( $accepted );
		$this->assertInstanceOf( 'WP_Error', $refused );
		$this->assertSame( 'style_bad_xml', $refused->get_error_code() );
	}

	public function test_validate_not_a_zip() {
		$path = wp_tempnam( 'notzip.zip' );
		file_put_contents( $path, 'this is not a zip archive' );
		$result = ExeLearning_Style_Package::validate( $path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_open_failed', $result->get_error_code() );
		wp_delete_file( $path );
	}

	public function test_validate_missing_config() {
		$zip_path = $this->make_zip( array( 'style.css' => '.x{}' ) );
		$result   = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_missing_config', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	public function test_validate_multiple_configs() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'   => $this->sample_config_xml( 'a' ),
				'b/config.xml' => $this->sample_config_xml( 'b' ),
				'style.css'    => 'x{}',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_multiple_configs', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	public function test_validate_unsafe_entry() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'      => $this->sample_config_xml( 'acme' ),
				'foo/../evil.css' => 'pwn',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_unsafe_entry', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	public function test_validate_mixed_roots() {
		$zip_path = $this->make_zip(
			array(
				'acme/config.xml' => $this->sample_config_xml( 'acme' ),
				'other/style.css' => 'x{}',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_mixed_roots', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	public function test_validate_bad_extension() {
		$zip_path = $this->make_zip(
			array(
				'config.xml' => $this->sample_config_xml( 'acme' ),
				'evil.php'   => '<?php echo 1; ?>',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_bad_extension', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	/**
	 * A root-level config.xml must not exempt nested files from the extension
	 * allowlist: server-executable or server-config files are refused at any depth.
	 *
	 * @dataProvider nested_forbidden_entry_provider
	 *
	 * @param string $entry Nested entry name.
	 */
	public function test_validate_rejects_nested_forbidden_file_when_config_sits_at_the_root( $entry ) {
		$zip_path = $this->make_zip(
			array(
				'config.xml' => $this->sample_config_xml( 'acme' ),
				'style.css'  => 'body{}',
				$entry       => 'payload',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_bad_extension', $result->get_error_code() );
	}

	public function nested_forbidden_entry_provider() {
		return array(
			'php'       => array( 'x/shell.php' ),
			'htaccess'  => array( 'x/.htaccess' ),
			'user.ini'  => array( 'x/.user.ini' ),
			'phtml'     => array( 'deep/er/a.phtml' ),
			'no suffix' => array( 'fonts/LICENSE' ),
		);
	}

	/**
	 * Directory entries carry no file type: archives made by tools that store
	 * them (most do) validate, with or without a root folder.
	 */
	public function test_validate_accepts_directory_entries() {
		$rooted = $this->make_zip(
			array(
				'config.xml'   => $this->sample_config_xml( 'acme' ),
				'img/'         => null,
				'img/logo.png' => 'binary',
			)
		);
		$folder = $this->make_zip(
			array(
				'acme/'            => null,
				'acme/config.xml'  => $this->sample_config_xml( 'acme' ),
				'acme/img/'        => null,
				'acme/img/logo.png' => 'binary',
			)
		);
		$rooted_result = ExeLearning_Style_Package::validate( $rooted, self::MAX );
		$folder_result = ExeLearning_Style_Package::validate( $folder, self::MAX );
		wp_delete_file( $rooted );
		wp_delete_file( $folder );
		$this->assertIsArray( $rooted_result );
		$this->assertIsArray( $folder_result );
		$this->assertSame( 'acme/', $folder_result['prefix'] );
	}

	/**
	 * A directory outside the package's root folder still breaks the single-root
	 * rule, even though directories carry no file type.
	 */
	public function test_validate_rejects_a_directory_outside_the_root_folder() {
		$zip_path = $this->make_zip(
			array(
				'acme/'           => null,
				'acme/config.xml' => $this->sample_config_xml( 'acme' ),
				'acme/style.css'  => 'body{}',
				'evil/'           => null,
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_mixed_roots', $result->get_error_code() );
	}

	/**
	 * Rejection messages quote the entry name escaped, since core prints
	 * settings errors without escaping.
	 */
	public function test_validate_escapes_entry_name_in_error_message() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'               => $this->sample_config_xml( 'acme' ),
				'<img src=x onerror=1>.x' => 'x',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertStringNotContainsString( '<img', $result->get_error_message() );
		$this->assertStringContainsString( '&lt;img', $result->get_error_message() );
	}

	public function test_validate_accepts_root_package() {
		$zip_path = $this->make_zip(
			array(
				'config.xml' => $this->sample_config_xml( 'acme-2026', 'Acme 2026', '1.0.0' ),
				'style.css'  => 'body{}',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertIsArray( $result );
		$this->assertSame( 'acme-2026', $result['config']['name'] );
		$this->assertSame( '', $result['prefix'] );
		wp_delete_file( $zip_path );
	}

	public function test_validate_accepts_single_root_folder() {
		$zip_path = $this->make_zip(
			array(
				'acme/config.xml' => $this->sample_config_xml( 'acme' ),
				'acme/style.css'  => 'body{}',
			)
		);
		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );
		$this->assertIsArray( $result );
		$this->assertSame( 'acme/', $result['prefix'] );
		wp_delete_file( $zip_path );
	}

	/* ---------------------------------------------------------------------
	 * extract_safely()
	 * ------------------------------------------------------------------- */

	public function test_extract_safely_writes_files() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'      => $this->sample_config_xml( 'acme' ),
				'style.css'       => 'body{color:red}',
				'assets/logo.svg' => '<svg></svg>',
			)
		);
		$dest = $this->temp_dir();
		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $dest, '' );
		$this->assertTrue( $result );
		$this->assertFileExists( $dest . '/style.css' );
		$this->assertFileExists( $dest . '/assets/logo.svg' );
		$this->assertSame( 'body{color:red}', file_get_contents( $dest . '/style.css' ) );
		wp_delete_file( $zip_path );
	}

	public function test_extract_safely_strips_prefix() {
		$zip_path = $this->make_zip(
			array(
				'acme/config.xml' => $this->sample_config_xml( 'acme' ),
				'acme/style.css'  => 'x{}',
			)
		);
		$dest = $this->temp_dir();
		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $dest, 'acme/' );
		$this->assertTrue( $result );
		$this->assertFileExists( $dest . '/style.css' );
		$this->assertFileExists( $dest . '/config.xml' );
		$this->assertFileDoesNotExist( $dest . '/acme/style.css' );
		wp_delete_file( $zip_path );
	}

	public function test_extract_safely_open_failure() {
		$path = wp_tempnam( 'broken.zip' );
		file_put_contents( $path, 'not a zip' );
		$result = ExeLearning_Style_Package::extract_safely( $path, $this->temp_dir(), '' );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_open_failed', $result->get_error_code() );
		wp_delete_file( $path );
	}

	public function test_extract_safely_rejects_unsafe_entry() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'      => $this->sample_config_xml( 'acme' ),
				'foo/../evil.css' => 'pwn',
			)
		);
		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $this->temp_dir(), '' );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_unsafe_entry', $result->get_error_code() );
		wp_delete_file( $zip_path );
	}

	/* ---------------------------------------------------------------------
	 * parse_config_xml()
	 * ------------------------------------------------------------------- */

	public function test_parse_config_xml_full() {
		$parsed = ExeLearning_Style_Package::parse_config_xml( $this->sample_config_xml( 'neo', 'Neo', '2.0' ) );
		$this->assertIsArray( $parsed );
		$this->assertSame( 'neo', $parsed['name'] );
		$this->assertSame( 'Neo', $parsed['title'] );
		$this->assertSame( '2.0', $parsed['version'] );
		$this->assertSame( 'Test', $parsed['author'] );
	}

	public function test_parse_config_xml_minimum() {
		$parsed = ExeLearning_Style_Package::parse_config_xml( '<?xml version="1.0"?><theme><name>min</name></theme>' );
		$this->assertIsArray( $parsed );
		$this->assertSame( 'min', $parsed['name'] );
		$this->assertSame( 'min', $parsed['title'] );
	}

	public function test_parse_config_xml_bad_xml() {
		$result = ExeLearning_Style_Package::parse_config_xml( 'not-xml<<<' );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'style_bad_xml', $result->get_error_code() );
	}

	public function test_parse_config_xml_missing_name() {
		$result = ExeLearning_Style_Package::parse_config_xml( '<?xml version="1.0"?><theme></theme>' );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'style_missing_name', $result->get_error_code() );
	}

	/* ---------------------------------------------------------------------
	 * is_unsafe_entry() / is_allowed_filename()
	 * ------------------------------------------------------------------- */

	/**
	 * @dataProvider unsafe_entry_provider
	 */
	public function test_is_unsafe_entry( $name, $unsafe ) {
		$this->assertSame( $unsafe, ExeLearning_Style_Package::is_unsafe_entry( $name ) );
	}

	public function unsafe_entry_provider() {
		return array(
			'empty'           => array( '', true ),
			'backslash'       => array( 'a\\b', true ),
			'absolute'        => array( '/abs.css', true ),
			'stream scheme'   => array( 'phar://x', true ),
			'parent at root'  => array( '../evil', true ),
			'parent mid path' => array( 'a/../b', true ),
			'parent at end'   => array( 'a/..', true ),
			'normal file'     => array( 'style.css', false ),
			'nested file'     => array( 'icons/a.svg', false ),
			'20 folders'      => array( str_repeat( 'a/', 20 ) . 'a.svg', false ),
			'21 folders'      => array( str_repeat( 'a/', 21 ) . 'a.svg', true ),
		);
	}

	/**
	 * @dataProvider allowed_filename_provider
	 */
	public function test_is_allowed_filename( $name, $allowed ) {
		$this->assertSame( $allowed, ExeLearning_Style_Package::is_allowed_filename( $name ) );
	}

	public function allowed_filename_provider() {
		return array(
			'css'          => array( 'style.css', true ),
			'svg nested'   => array( 'icons/a.svg', true ),
			'upper case'   => array( 'img/Logo.PNG', true ),
			'php'          => array( 'evil.php', false ),
			'php upper'    => array( 'x/SHELL.PHP', false ),
			'php inside'   => array( 'x/shell.php.css', false ),
			'two dots'     => array( 'css/theme.min.css', true ),
			'htaccess'     => array( 'x/.htaccess', false ),
			'no extension' => array( 'Makefile', false ),
			'directory'    => array( 'assets/', false ),
			'empty'        => array( '', false ),
		);
	}

	/* ---------------------------------------------------------------------
	 * find_css_files()
	 * ------------------------------------------------------------------- */

	public function test_find_css_files_prioritizes_style_css() {
		$dir = $this->temp_dir();
		file_put_contents( $dir . '/theme.css', 'a{}' );
		file_put_contents( $dir . '/style.css', 'b{}' );
		$found = ExeLearning_Style_Package::find_css_files( $dir );
		$this->assertSame( 'style.css', $found[0] );
		$this->assertContains( 'theme.css', $found );
	}

	public function test_find_css_files_empty_when_none() {
		$this->assertSame( array(), ExeLearning_Style_Package::find_css_files( $this->temp_dir() ) );
	}

	/* ---------------------------------------------------------------------
	 * build_entry()
	 * ------------------------------------------------------------------- */

	public function test_build_entry_full() {
		$zip_path = $this->make_zip( array( 'config.xml' => $this->sample_config_xml( 'acme' ) ) );
		$config   = array(
			'title'       => 'Acme',
			'version'     => '1.2.3',
			'author'      => 'Me',
			'license'     => 'MIT',
			'description' => 'Desc',
		);
		$entry = ExeLearning_Style_Package::build_entry( $config, 'acme', $zip_path, array( 'style.css' ) );
		$this->assertSame( 'Acme', $entry['title'] );
		$this->assertSame( '1.2.3', $entry['version'] );
		$this->assertTrue( $entry['enabled'] );
		$this->assertSame( array( 'style.css' ), $entry['css_files'] );
		$this->assertStringStartsWith( 'sha256:', $entry['checksum'] );
		$this->assertGreaterThan( 0, $entry['size'] );
		wp_delete_file( $zip_path );
	}

	public function test_build_entry_falls_back_to_slug_title() {
		$entry = ExeLearning_Style_Package::build_entry( array(), 'fallback', '/no/such/file.zip', array() );
		$this->assertSame( 'fallback', $entry['title'] );
		$this->assertSame( '', $entry['version'] );
		$this->assertSame( '', $entry['checksum'] );
		$this->assertSame( 0, $entry['size'] );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Create an empty temp directory tracked for cleanup.
	 *
	 * @return string Directory path (no trailing slash).
	 */
	private function temp_dir() {
		$dir = wp_tempnam( 'style-pkg' );
		wp_delete_file( $dir );
		wp_mkdir_p( $dir );
		$this->temp_dirs[] = $dir;
		return $dir;
	}

	/**
	 * Build a ZIP file containing the given entries in a temp location.
	 *
	 * @param array<string,string> $entries Map of entry-name => contents.
	 * @return string Absolute path to the created ZIP.
	 */
	private function make_zip( array $entries ) {
		$path = wp_tempnam( 'pkg-test.zip' );
		wp_delete_file( $path );
		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $path, ZipArchive::CREATE ) );
		foreach ( $entries as $name => $contents ) {
			if ( '/' === substr( $name, -1 ) ) {
				$zip->addEmptyDir( rtrim( $name, '/' ) );
				continue;
			}
			$zip->addFromString( $name, $contents );
		}
		$zip->close();
		return $path;
	}

	/**
	 * Build a ZIP that declares sizes ZipArchive would never write.
	 *
	 * @param array<string,array{0:string,1:?int}> $files Contents and declared size by name; null declares the real one.
	 * @return string ZIP bytes, with the sizes in ZIP64 fields.
	 */
	private function zip64( array $files ) {
		$body  = '';
		$index = '';
		foreach ( $files as $name => list( $contents, $size ) ) {
			$packed = gzdeflate( $contents );
			$extra  = pack( 'vvPP', 1, 16, $size ?? strlen( $contents ), strlen( $packed ) );
			$header = pack( 'vvvvvVVVvv', 45, 0, 8, 0, 33, crc32( $contents ), 0xFFFFFFFF, 0xFFFFFFFF, strlen( $name ), strlen( $extra ) );
			$index .= "PK\x01\x02" . pack( 'v', 45 ) . $header . pack( 'vvvVV', 0, 0, 0, 0, strlen( $body ) ) . $name . $extra;
			$body  .= "PK\x03\x04" . $header . $name . $extra . $packed;
		}
		$count = count( $files );
		return $body . $index . "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, $count, $count, strlen( $index ), strlen( $body ), 0 );
	}

	/**
	 * Minimal valid eXeLearning style config.xml.
	 *
	 * @param string $name    Theme id.
	 * @param string $title   Human-readable title.
	 * @param string $version Version string.
	 * @return string
	 */
	private function sample_config_xml( $name, $title = '', $version = '1.0.0' ) {
		$title = '' === $title ? ucfirst( $name ) : $title;
		return '<?xml version="1.0"?>'
			. '<theme>'
			. '<name>' . esc_html( $name ) . '</name>'
			. '<title>' . esc_html( $title ) . '</title>'
			. '<version>' . esc_html( $version ) . '</version>'
			. '<author>Test</author>'
			. '<license>CC-BY-SA</license>'
			. '<description>Test theme.</description>'
			. '</theme>';
	}

	/* ---------------------------------------------------------------------
	 * Security: XXE + field sanitization
	 * ------------------------------------------------------------------- */

	public function test_parse_config_xml_rejects_doctype_xxe() {
		$xxe = '<?xml version="1.0"?>'
			. '<!DOCTYPE config [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
			. '<theme><name>t</name><title>&xxe;</title></theme>';
		$result = ExeLearning_Style_Package::parse_config_xml( $xxe );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'style_bad_xml', $result->get_error_code() );
	}

	/**
	 * A search in the text finds no DOCTYPE in UTF-16, so the parsed document is
	 * checked too. The encoding itself is fine.
	 */
	public function test_parse_config_xml_rejects_a_doctype_in_utf16() {
		$config = static function ( $doctype ) {
			return mb_convert_encoding( '<?xml version="1.0" encoding="UTF-16"?>' . $doctype . '<theme><name>acme</name></theme>', 'UTF-16', 'UTF-8' );
		};

		$accepted = ExeLearning_Style_Package::parse_config_xml( $config( '' ) );
		$refused  = ExeLearning_Style_Package::parse_config_xml( $config( '<!DOCTYPE theme>' ) );

		$this->assertIsArray( $accepted );
		$this->assertSame( 'acme', $accepted['name'] );
		$this->assertInstanceOf( 'WP_Error', $refused );
		$this->assertSame( 'style_bad_xml', $refused->get_error_code() );
	}

	/**
	 * Errors that do not stop the parser are not stored, and the way of handling
	 * them that was set before stays.
	 */
	public function test_parse_config_xml_does_not_store_parser_errors() {
		$previous = libxml_use_internal_errors( true );

		$config = ExeLearning_Style_Package::parse_config_xml( '<theme><name>acme</name><undeclared:prefix/><a xml:id="1"/></theme>' );

		$this->assertIsArray( $config );
		$this->assertSame( array(), libxml_get_errors() );
		$this->assertTrue( libxml_use_internal_errors( $previous ) );
	}

	public function test_parse_config_xml_does_not_disclose_files_via_entity() {
		// Even if a DOCTYPE somehow parsed, the entity must not be substituted
		// with file contents. We assert the title never contains a known token.
		$tmp = wp_tempnam( 'secret' );
		file_put_contents( $tmp, 'TOPSECRET-XXE-TOKEN' );
		$xxe = '<?xml version="1.0"?>'
			. '<!DOCTYPE config [<!ENTITY xxe SYSTEM "file://' . $tmp . '">]>'
			. '<theme><name>t</name><title>&xxe;</title></theme>';
		$result = ExeLearning_Style_Package::parse_config_xml( $xxe );
		// DOCTYPE is rejected outright, so this is a WP_Error and nothing leaks.
		$this->assertInstanceOf( 'WP_Error', $result );
		if ( is_array( $result ) ) {
			$this->assertStringNotContainsString( 'TOPSECRET-XXE-TOKEN', $result['title'] );
		}
		wp_delete_file( $tmp );
	}

	public function test_parse_config_xml_sanitizes_markup_fields() {
		$xml = '<?xml version="1.0"?><theme>'
			. '<name>t</name>'
			. '<title>A&lt;img src=x onerror=alert(1)&gt;B</title>'
			. '<description>D&lt;script&gt;evil&lt;/script&gt;</description>'
			. '</theme>';
		$result = ExeLearning_Style_Package::parse_config_xml( $xml );
		$this->assertIsArray( $result );
		$this->assertStringNotContainsString( '<', $result['title'] );
		$this->assertStringNotContainsString( '<', $result['description'] );
	}

	/* ---------------------------------------------------------------------
	 * validate(): config and layout errors
	 * ------------------------------------------------------------------- */

	/**
	 * A config.xml that is not well-formed XML fails validation instead of
	 * producing a half-parsed theme.
	 */
	public function test_validate_rejects_a_config_that_is_not_valid_xml() {
		$zip_path = $this->make_zip( array( 'config.xml' => '<theme><name>broken' ) );

		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );

		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'style_bad_xml', $result->get_error_code() );
	}

	/**
	 * With config.xml at the archive root, nested folders are part of the
	 * package and must not be mistaken for a second root.
	 */
	public function test_validate_allows_subdirectories_when_config_sits_at_the_root() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'    => $this->sample_config_xml( 'rooted' ),
				'style.css'     => 'body{}',
				'img/logo.png'  => 'binary',
				'css/print.css' => 'p{}',
			)
		);

		$result = ExeLearning_Style_Package::validate( $zip_path, self::MAX );

		wp_delete_file( $zip_path );
		$this->assertIsArray( $result );
		$this->assertSame( '', $result['prefix'] );
	}

	/* ---------------------------------------------------------------------
	 * extract_safely()
	 * ------------------------------------------------------------------- */

	/**
	 * extract_safely() re-checks every entry: an archive that escapes its own
	 * directory is refused even when it is passed straight to extraction.
	 */
	public function test_extract_safely_refuses_an_entry_that_escapes_the_package() {
		$zip_path = $this->make_zip(
			array(
				'theme/config.xml' => $this->sample_config_xml( 'evil' ),
				'theme/../hack.css' => 'body{}',
			)
		);
		$dest = $this->temp_dir();

		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $dest, 'theme/' );

		wp_delete_file( $zip_path );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_unsafe_entry', $result->get_error_code() );
	}

	/**
	 * The wrapper folder itself is stripped, not recreated inside the
	 * destination, and unrelated roots are skipped.
	 */
	public function test_extract_safely_strips_the_wrapper_folder() {
		$zip_path = wp_tempnam( 'wrapped.zip' );
		wp_delete_file( $zip_path );
		$zip = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE );
		$zip->addEmptyDir( 'theme' );
		$zip->addFromString( 'theme/config.xml', $this->sample_config_xml( 'wrapped' ) );
		$zip->addFromString( 'theme/style.css', 'body{}' );
		$zip->addFromString( 'other/readme.txt', 'ignored' );
		$zip->close();

		$dest   = $this->temp_dir();
		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $dest, 'theme/' );

		wp_delete_file( $zip_path );
		$this->assertTrue( $result );
		$this->assertFileExists( $dest . '/style.css' );
		$this->assertDirectoryDoesNotExist( $dest . '/theme' );
		$this->assertFileDoesNotExist( $dest . '/readme.txt' );
	}

	/**
	 * A destination that cannot be created surfaces as an error rather than a
	 * silently empty style directory.
	 */
	public function test_extract_safely_reports_a_destination_it_cannot_create() {
		$zip_path = $this->make_zip(
			array(
				'config.xml'    => $this->sample_config_xml( 'nodest' ),
				'css/style.css' => 'body{}',
			)
		);
		// A regular file cannot have children, so mkdir below it always fails.
		$blocker = wp_tempnam( 'blocker' );

		$result = ExeLearning_Style_Package::extract_safely( $zip_path, $blocker . '/dest', '' );

		wp_delete_file( $zip_path );
		wp_delete_file( $blocker );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'zip_mkdir_failed', $result->get_error_code() );
	}

	/* ---------------------------------------------------------------------
	 * Entry helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Directory entries create the directory and read nothing from the archive.
	 */
	public function test_write_entry_creates_directory_entries() {
		$dest   = $this->temp_dir();
		$method = new ReflectionMethod( ExeLearning_Style_Package::class, 'write_entry' );
		$method->setAccessible( true );

		$result = $method->invoke( null, new ZipArchive(), 0, 'theme/icons/', 'icons/', $dest );

		$this->assertTrue( $result );
		$this->assertDirectoryExists( $dest . '/icons' );
	}

	/**
	 * strip_prefix() keeps root entries as they are, drops the prefix folder
	 * itself, and rejects entries belonging to a different root.
	 */
	public function test_strip_prefix_handles_every_entry_shape() {
		$method = new ReflectionMethod( ExeLearning_Style_Package::class, 'strip_prefix' );
		$method->setAccessible( true );

		$this->assertSame( 'style.css', $method->invoke( null, 'style.css', '' ) );
		$this->assertSame( 'style.css', $method->invoke( null, 'theme/style.css', 'theme/' ) );
		$this->assertNull( $method->invoke( null, 'theme/', 'theme/' ) );
		$this->assertNull( $method->invoke( null, 'other/style.css', 'theme/' ) );
	}

}
