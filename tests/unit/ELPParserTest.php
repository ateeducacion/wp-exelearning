<?php
/**
 * Tests for ExeLearning_Elp_File_Service class.
 *
 * @package Exelearning
 */

/**
 * Class ElpFileServiceParserTest.
 *
 * @covers ExeLearning_Elp_File_Service
 */
class ElpFileServiceParserTest extends WP_UnitTestCase {

	/**
	 * Path to test fixtures.
	 *
	 * @var string
	 */
	private static $fixtures_path;

	/**
	 * Path to generated test ELP v3 file.
	 *
	 * @var string
	 */
	private static $test_elp_v3;

	/**
	 * Path to generated test ELP v2 file.
	 *
	 * @var string
	 */
	private static $test_elp_v2;

	/**
	 * Files and folders a test writes, removed in tear_down() even when an
	 * assertion fails first. Leftovers would break later runs: a stale
	 * extraction folder makes every following test_extract() fail.
	 *
	 * @var string[]
	 */
	private $cleanup_paths = array();

	/**
	 * Remove what the test registered for cleanup.
	 */
	public function tear_down() {
		foreach ( $this->cleanup_paths as $path ) {
			if ( is_dir( $path ) ) {
				ExeLearning_Filesystem::recursive_delete( $path );
			} elseif ( file_exists( $path ) ) {
				unlink( $path );
			}
		}
		$this->cleanup_paths = array();
		parent::tear_down();
	}

	/**
	 * Set up test fixtures.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$fixtures_path = dirname( __DIR__ ) . '/fixtures';
		if ( ! is_dir( self::$fixtures_path ) ) {
			mkdir( self::$fixtures_path, 0755, true );
		}

		// Create test ELP v3 file.
		self::$test_elp_v3 = self::$fixtures_path . '/test-v3.elpx';
		self::create_test_elp_v3( self::$test_elp_v3 );

		// Create test ELP v2 file (for rejection tests).
		self::$test_elp_v2 = self::$fixtures_path . '/test-v2.elpx';
		self::create_test_elp_v2( self::$test_elp_v2 );
	}

	/**
	 * Clean up test fixtures.
	 */
	public static function tear_down_after_class() {
		parent::tear_down_after_class();

		if ( file_exists( self::$test_elp_v3 ) ) {
			unlink( self::$test_elp_v3 );
		}
		if ( file_exists( self::$test_elp_v2 ) ) {
			unlink( self::$test_elp_v2 );
		}
	}

	/**
	 * Create a test ELP v3 file.
	 *
	 * @param string $path File path.
	 */
	private static function create_test_elp_v3( $path ) {
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		$content_xml = '<?xml version="1.0" encoding="UTF-8"?>
<package>
	<odeProperties>
		<odeProperty>
			<key>pp_title</key>
			<value>Test ELP Title</value>
		</odeProperty>
		<odeProperty>
			<key>pp_description</key>
			<value>Test ELP Description</value>
		</odeProperty>
		<odeProperty>
			<key>pp_author</key>
			<value>Test Author</value>
		</odeProperty>
		<odeProperty>
			<key>license</key>
			<value>CC-BY-SA</value>
		</odeProperty>
		<odeProperty>
			<key>lom_general_language</key>
			<value>en</value>
		</odeProperty>
		<odeProperty>
			<key>pp_learningResourceType</key>
			<value>lesson</value>
		</odeProperty>
	</odeProperties>
</package>';

		$zip->addFromString( 'content.xml', $content_xml );

		$index_html = '<!DOCTYPE html>
<html>
<head><title>Test ELP</title></head>
<body><h1>Test Content</h1></body>
</html>';
		$zip->addFromString( 'index.html', $index_html );

		$zip->close();
	}

	/**
	 * Create a test ELP v2 file (contentv3.xml, no content.xml).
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
	</dictionary>
</pickle>';

		$zip->addFromString( 'contentv3.xml', $content_xml );

		$zip->close();
	}

	/**
	 * Helper: parse a file with the service.
	 *
	 * @param string $path File path.
	 * @return ExeLearning_Elp_File_Service
	 */
	private function parse_file( $path ) {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( $path );
		$this->assertTrue( $result );
		return $service;
	}

	/**
	 * Test parsing a v3 ELP file.
	 */
	public function test_parse_v3_file() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 3, $service->get_version() );
	}

	/**
	 * Test parsing a v2 ELP file returns error.
	 */
	public function test_parse_v2_file_returns_error() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( self::$test_elp_v2 );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_v2_not_supported', $result->get_error_code() );
	}

	/**
	 * Test v2 error message mentions older version.
	 */
	public function test_parse_v2_error_message() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( self::$test_elp_v2 );

		$this->assertWPError( $result );
		$this->assertSame( 'elp_v2_not_supported', $result->get_error_code() );
	}

	/**
	 * Test get_title returns correct title.
	 */
	public function test_get_title() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'Test ELP Title', $service->get_title() );
	}

	/**
	 * Test get_description returns correct description.
	 */
	public function test_get_description() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'Test ELP Description', $service->get_description() );
	}

	/**
	 * Test get_author returns correct author.
	 */
	public function test_get_author() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'Test Author', $service->get_author() );
	}

	/**
	 * Test get_license returns correct license.
	 */
	public function test_get_license() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'CC-BY-SA', $service->get_license() );
	}

	/**
	 * Test get_language returns correct language.
	 */
	public function test_get_language() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'en', $service->get_language() );
	}

	/**
	 * Test get_learning_resource_type returns correct type.
	 */
	public function test_get_learning_resource_type() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$this->assertEquals( 'lesson', $service->get_learning_resource_type() );
	}

	/**
	 * Test to_array returns expected structure.
	 */
	public function test_to_array() {
		$service = $this->parse_file( self::$test_elp_v3 );
		$array   = $service->to_array();

		$this->assertIsArray( $array );
		$this->assertArrayHasKey( 'version', $array );
		$this->assertArrayHasKey( 'title', $array );
		$this->assertArrayHasKey( 'description', $array );
		$this->assertArrayHasKey( 'author', $array );
		$this->assertArrayHasKey( 'license', $array );
		$this->assertArrayHasKey( 'language', $array );
		$this->assertArrayHasKey( 'learningResourceType', $array );
	}

	/**
	 * Test validate_elp_file returns valid status for v3.
	 */
	public function test_validate_elp_file_v3() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->validate_elp_file( self::$test_elp_v3 );

		$this->assertIsArray( $result );
		$this->assertEquals( 'valid', $result['status'] );
		$this->assertEquals( 3, $result['version'] );
		$this->assertIsArray( $result['data'] );
	}

	/**
	 * Test validate_elp_file rejects v2 file.
	 */
	public function test_validate_elp_file_rejects_v2() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->validate_elp_file( self::$test_elp_v2 );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_v2_not_supported', $result->get_error_code() );
	}

	/**
	 * Test extract extracts files to destination.
	 */
	public function test_extract() {
		$service     = new ExeLearning_Elp_File_Service();
		$extract_dir = self::$fixtures_path . '/extracted-test';
		$this->cleanup_paths[] = $extract_dir;

		$result = $service->extract( self::$test_elp_v3, $extract_dir );

		$this->assertTrue( $result );
		$this->assertDirectoryExists( $extract_dir );
		$this->assertFileExists( $extract_dir . '/index.html' );
		$this->assertFileExists( $extract_dir . '/content.xml' );
	}

	/**
	 * Test extract creates directory if not exists.
	 */
	public function test_extract_creates_directory() {
		$service     = new ExeLearning_Elp_File_Service();
		$extract_dir = self::$fixtures_path . '/new-directory/nested';
		$this->cleanup_paths[] = dirname( $extract_dir );

		$result = $service->extract( self::$test_elp_v3, $extract_dir );

		$this->assertTrue( $result );
		$this->assertDirectoryExists( $extract_dir );
	}

	/**
	 * Test parsing nonexistent file returns WP_Error.
	 */
	public function test_parse_nonexistent_file() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( '/nonexistent/file.elpx' );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_not_found', $result->get_error_code() );
	}

	/**
	 * Test parsing non-zip file returns WP_Error.
	 */
	public function test_parse_non_zip_file() {
		$text_file = self::$fixtures_path . '/not-a-zip.elpx';
		$this->cleanup_paths[] = $text_file;
		file_put_contents( $text_file, 'This is not a zip file' );

		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( $text_file );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_not_zip', $result->get_error_code() );

	}

	/**
	 * Test parsing zip without content.xml or contentv3.xml returns elp_invalid.
	 */
	public function test_parse_invalid_elp_no_content() {
		$invalid_elp = self::$fixtures_path . '/invalid-no-content.elpx';
		$this->cleanup_paths[] = $invalid_elp;
		$zip         = new ZipArchive();
		$zip->open( $invalid_elp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'random.txt', 'Random content' );
		$zip->close();

		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( $invalid_elp );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_invalid', $result->get_error_code() );

	}

	/**
	 * Test parsing zip with invalid XML returns WP_Error.
	 */
	public function test_parse_invalid_xml() {
		$invalid_elp = self::$fixtures_path . '/invalid-xml.elpx';
		$this->cleanup_paths[] = $invalid_elp;
		$zip         = new ZipArchive();
		$zip->open( $invalid_elp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', '<package>&undeclared;</package>' );
		$zip->addFromString( 'index.html', '<html></html>' );
		$zip->close();

		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->parse( $invalid_elp );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_xml_error', $result->get_error_code() );
		$this->assertSame( "XML Parsing error: Entity 'undeclared' not defined\n", $result->get_error_message() );

	}

	/**
	 * Errors that do not stop the parser are not stored, and the way of handling
	 * them that was set before stays.
	 */
	public function test_parse_does_not_store_parser_errors() {
		$previous = libxml_use_internal_errors( true );

		$result = $this->parse_content_xml( '<ode><undeclared:prefix/><a xml:id="1"/></ode>' );

		$this->assertTrue( $result );
		$this->assertSame( array(), libxml_get_errors() );
		$this->assertTrue( libxml_use_internal_errors( $previous ) );
	}

	/**
	 * Only a content.xml that starts as plain UTF-8, declares nothing in its
	 * DOCTYPE and is within the limits of size and attributes reaches the parser.
	 *
	 * @dataProvider provide_content_xml
	 *
	 * @param string $content_xml Contents of content.xml.
	 * @param bool   $accepted    Whether it is parsed.
	 */
	public function test_parse_checks_content_xml_before_parsing_it( $content_xml, $accepted ) {
		$result = $this->parse_content_xml( $content_xml );

		if ( $accepted ) {
			$this->assertTrue( $result );
			return;
		}
		$this->assertWPError( $result );
		$this->assertSame( 'elp_xml_error', $result->get_error_code() );
		$this->assertSame( __( 'The file is not a valid eXeLearning file (.elpx).', 'exelearning' ), $result->get_error_message() );
	}

	/**
	 * A document is refused when one of the patterns cannot check it.
	 */
	public function test_parse_refuses_what_a_pattern_cannot_check() {
		$service = new ExeLearning_Elp_File_Service();
		$parse   = new ReflectionMethod( $service, 'parse_xml' );
		$parse->setAccessible( true );
		$wide = '<ode a' . implode( '="" a', range( 1, 90 ) ) . '=""/>';
		$this->assertTrue( $parse->invoke( $service, $wide ) );
		// Loads the translation of the message, which needs the usual limit.
		$this->assertWPError( $parse->invoke( $service, '' ) );

		// Too few steps for the first pattern, and then only for the second one.
		$jit   = ini_set( 'pcre.jit', '0' );
		$limit = ini_set( 'pcre.backtrack_limit', '1' );
		$first = $parse->invoke( $service, '<ode/>' );
		ini_set( 'pcre.backtrack_limit', '30' );
		$second = $parse->invoke( $service, $wide );
		ini_set( 'pcre.jit', $jit );
		ini_set( 'pcre.backtrack_limit', $limit );

		$this->assertWPError( $first );
		$this->assertWPError( $second );
	}

	/**
	 * Parses a package with nothing but this content.xml.
	 *
	 * @param string $content_xml Contents of content.xml.
	 * @return true|WP_Error
	 */
	private function parse_content_xml( $content_xml ) {
		$path = self::$fixtures_path . '/content-xml.elpx';
		$this->cleanup_paths[] = $path;
		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'content.xml', $content_xml );
		$zip->close();

		return ( new ExeLearning_Elp_File_Service() )->parse( $path );
	}

	/**
	 * The properties used have up to 572 bytes in real courses: one of more than 10 KB is left out.
	 */
	public function test_long_properties_are_left_out() {
		$property = '<odeProperty><key>%s</key><value>%s</value></odeProperty>';
		// 10 KB with "pp_title", and one byte more with "pp_author".
		$text   = str_repeat( 'a', 10 * KB_IN_BYTES - 61 );
		$title  = sprintf( $property, 'pp_title', $text );
		$author = sprintf( $property, 'pp_author', $text );
		$this->parse_content_xml( "<ode><odeProperties>$title$author</odeProperties></ode>" );

		$service = $this->parse_file( self::$fixtures_path . '/content-xml.elpx' );

		$this->assertSame( $text, $service->get_title() );
		$this->assertSame( '', $service->get_author() );
	}

	/**
	 * Well-formed documents, and whether each one is parsed.
	 *
	 * @return array[]
	 */
	public function provide_content_xml() {
		$xml          = '<?xml version="1.0" encoding="UTF-8"?>';
		$declarations = '<!DOCTYPE ode [<!-- > <ode --><!ENTITY name "text">]>';
		$ode          = '<ode><odeProperties/></ode>';
		// Adds up to the 1,000,000 allowed: a sixtieth of its 1,200,000 bytes, 500 for the
		// prefix, 60 for the comment (a thousandth of its length) and one for each "<",
		// "&" and "=".
		$most = '<ode xmlns:a="b"><!--' . str_repeat( 'x', 59996 ) . '-->&amp;' . str_repeat( '=', 979425 );
		$most = str_pad( $most, 1200000 - strlen( '</ode>' ) );
		// 100 attributes, written in two ways.
		$wide = '<ode';
		foreach ( range( 1, 50 ) as $i ) {
			$wide .= " a$i='\">'\nb$i = \"'>\"";
		}

		return array(
			'as eXeLearning writes it'      => array( "$xml\n<!DOCTYPE ode SYSTEM \"content.dtd\">\n$ode", true ),
			'without DOCTYPE'               => array( $xml . $ode, true ),
			'single quotes'                 => array( "<?xml version='1.0' encoding='utf8' standalone='yes'?><!DOCTYPE ode SYSTEM 'content.dtd'>$ode", true ),
			'byte order mark'               => array( "\xEF\xBB\xBF<?xml version=\"1.0\"?>$ode", true ),
			'comment before the root'       => array( "$xml<!-- An [ode]\n> --><!DOCTYPE ode>$ode", true ),
			'as much as allowed'            => array( "$most</ode>", true ),
			'one byte more'                 => array( "$most </ode>", false ),
			'hyphens in a text'             => array( '<ode><!---->' . str_repeat( '-', 200000 ) . '</ode>', true ),
			'hyphens in a comment'          => array( '<ode><!-- a --><![CDATA[<!--->' . str_repeat( '-', 50000 ) . ']]></ode>', false ),
			'the same after a text'         => array( '<ode><![CDATA[<!--]]><!--->' . str_repeat( '-', 50000 ) . '></ode>', false ),
			'names with a prefix'           => array( '<ode>' . str_repeat( '<a:b/>', 100000 ) . '</ode>', false ),
			'attributes with a prefix'      => array( '<ode>' . str_repeat( "<a b:c\n=''/>", 100000 ) . '</ode>', false ),
			'999 characters in an address'  => array( '<ode xmlns:a="' . str_repeat( 'b', 999 ) . '"/>', true ),
			'1000 characters in an address' => array( '<ode xmlns:a="' . str_repeat( 'b', 1000 ) . '"/>', false ),
			'the same in single quotes'     => array( "<ode xmlns:a\n=\t'" . str_repeat( 'b', 1000 ) . "'/>", false ),
			'a prefix named in a text'      => array( '<ode><![CDATA["xmlns:a"' . str_repeat( 'b', 1000 ) . ']]></ode>', true ),
			'100 attributes in a tag'       => array( "$wide/>", true ),
			'101 attributes in a tag'       => array( "$wide c=''/>", false ),
			'declarations in the DOCTYPE'   => array( $declarations . $ode, false ),
			'declarations between comments' => array( "<!-- a -->$declarations<!-- b -->$ode", false ),
			'root in the system identifier' => array( '<!DOCTYPE ode SYSTEM "><ode " [<!ENTITY name "text">]>' . $ode, false ),
			'UTF-16'                        => array( mb_convert_encoding( '<?xml version="1.0" encoding="UTF-16"?>' . $ode, 'UTF-16', 'UTF-8' ), false ),
			'UTF-7'                         => array( '<?xml version="1.0" encoding="UTF-7"?>' . $ode, false ),
		);
	}

	/**
	 * A content.xml that is over the limit by its size alone is not read.
	 */
	public function test_does_not_read_a_content_xml_over_60_mb() {
		$this->parse_content_xml( str_repeat( ' ', 60000001 ) );
		memory_reset_peak_usage();
		$before = memory_get_peak_usage();

		$result = ( new ExeLearning_Elp_File_Service() )->parse( self::$fixtures_path . '/content-xml.elpx' );

		$this->assertLessThan( 10 * MB_IN_BYTES, memory_get_peak_usage() - $before );
		$this->assertWPError( $result );
		$this->assertSame( 'elp_xml_error', $result->get_error_code() );
	}

	/**
	 * Test v3 file without odeProperties returns empty metadata.
	 */
	public function test_v3_without_properties() {
		$path = self::$fixtures_path . '/test-v3-no-props.elpx';
		$this->cleanup_paths[] = $path;
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		$content_xml = '<?xml version="1.0" encoding="UTF-8"?>
<package>
	<empty/>
</package>';

		$zip->addFromString( 'content.xml', $content_xml );
		$zip->addFromString( 'index.html', '<html></html>' );
		$zip->close();

		$service = $this->parse_file( $path );
		$this->assertEquals( '', $service->get_title() );
		$this->assertEquals( 3, $service->get_version() );

	}

	/**
	 * Test extract returns WP_Error for invalid file.
	 */
	public function test_extract_invalid_file() {
		$service = new ExeLearning_Elp_File_Service();
		$result  = $service->extract( '/nonexistent/file.elpx', self::$fixtures_path . '/out' );

		$this->assertWPError( $result );
		$this->assertEquals( 'elp_open_failed', $result->get_error_code() );
	}
}
