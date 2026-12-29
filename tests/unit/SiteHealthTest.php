<?php
/**
 * Tests for ExeLearning_Site_Health class.
 *
 * @package Exelearning
 */

/**
 * Class SiteHealthTest.
 *
 * @covers ExeLearning_Site_Health
 */
class SiteHealthTest extends WP_UnitTestCase {

	/**
	 * Test instance.
	 *
	 * @var ExeLearning_Site_Health
	 */
	private $site_health;

	/**
	 * Addresses the test asked for.
	 *
	 * @var string[]
	 */
	private $requested = array();

	/**
	 * Arguments of the last request.
	 *
	 * @var array
	 */
	private $request_args = array();

	/**
	 * Set up test fixtures.
	 */
	public function set_up() {
		parent::set_up();
		$this->site_health = new ExeLearning_Site_Health();
	}

	/**
	 * Answer the requests of the test in place of a web server.
	 *
	 * @param callable $answer Receives the path of the requested file and its address, and returns the response.
	 */
	private function serve( $answer ) {
		$this->requested = array();
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answer ) {
				$this->requested[]  = $url;
				$this->request_args = $args;
				$uploads            = wp_upload_dir();
				return $answer( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ), $url );
			},
			10,
			3
		);
	}

	/**
	 * A server that hands out the files of the uploads directory, and answers
	 * for the documents of the content directory as the test says.
	 *
	 * @param callable $answer Receives the path of the requested document and returns the response.
	 */
	private function serve_documents( $answer ) {
		$this->serve(
			function ( $path ) use ( $answer ) {
				return str_contains( $path, '/exelearning/' ) ? $answer( $path ) : $this->file( $path );
			}
		);
	}

	/**
	 * A response with a status code and a body.
	 *
	 * @param int    $code Status code.
	 * @param string $body Body.
	 * @return array
	 */
	private function response( $code, $body = '' ) {
		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => $body,
			'headers'  => array(),
			'cookies'  => array(),
		);
	}

	/**
	 * The file a request asks for, as a server that hands it out would send it.
	 *
	 * @param string $path Path of the file.
	 * @return array
	 */
	private function file( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return $this->response( 200, file_get_contents( $path ) );
	}

	/**
	 * The test joins the ones Site Health runs on its screen, and stays out of the scheduled run.
	 */
	public function test_registers_a_direct_test() {
		$tests = apply_filters(
			'site_status_tests',
			array(
				'direct' => array(),
				'async'  => array(),
			)
		);

		$test = $tests['direct']['exelearning_content_directory'];
		$this->assertIsCallable( $test['test'] );
		$this->assertNotEmpty( $test['label'] );
		$this->assertTrue( $test['skip_cron'] );
	}

	/**
	 * A server that hands out the page fails the test, and is not asked for the other documents.
	 */
	public function test_is_critical_when_the_server_serves_the_page() {
		$this->serve_documents(
			function ( $path ) {
				return $this->file( $path );
			}
		);

		$result = $this->site_health->test_content_directory();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( 'exelearning_content_directory', $result['test'] );
		$this->assertSame( 2, substr_count( $result['description'], '<p>' ) );
		$this->assertStringContainsString( '<a href=', $result['actions'] );
		$this->assertCount( 2, $this->requested );
	}

	/**
	 * A server that hands out one kind of document fails the test, whatever it does with the others.
	 */
	public function test_is_critical_when_the_server_serves_one_kind_of_document() {
		$others = array(
			$this->response( 403 ),
			$this->response( 500 ),
			new WP_Error( 'http_request_failed', 'Connection reset' ),
		);
		foreach ( $others as $other ) {
			$this->serve_documents(
				function ( $path ) use ( $other ) {
					return str_ends_with( $path, '.svg' ) ? $this->file( $path ) : $other;
				}
			);

			$this->assertSame( 'critical', $this->site_health->test_content_directory()['status'] );
		}
	}

	/**
	 * A server that refuses every document passes the test.
	 */
	public function test_is_good_when_the_server_refuses_the_documents() {
		$labels = array();
		foreach ( array( 403, 404 ) as $code ) {
			$this->serve_documents(
				function () use ( $code ) {
					return $this->response( $code, 'Refused' );
				}
			);

			$result = $this->site_health->test_content_directory();

			$this->assertSame( 'good', $result['status'] );
			$this->assertSame( '', $result['actions'] );
			$this->assertSame( 1, substr_count( $result['description'], '<p>' ) );
			$this->assertNotEmpty( $result['badge']['label'] );
			$labels[] = $result['label'];
		}
		$this->assertNotEmpty( $labels[0] );
		$this->assertSame( $labels[0], $labels[1] );
	}

	/**
	 * An answer that is neither the document nor a refusal says nothing about the server.
	 */
	public function test_is_recommended_when_an_answer_is_not_a_refusal() {
		foreach ( array( 200, 301, 401, 500, 503 ) as $code ) {
			$this->serve_documents(
				function ( $path ) use ( $code ) {
					return str_ends_with( $path, '.htm' ) ? $this->response( $code, 'Checking your browser' ) : $this->response( 403 );
				}
			);

			$result = $this->site_health->test_content_directory();

			$this->assertSame( 'recommended', $result['status'] );
			$this->assertStringContainsString( '<a href=', $result['actions'] );
		}
	}

	/**
	 * Requests for the documents that get no answer say nothing about the server either.
	 */
	public function test_is_recommended_when_the_requests_fail() {
		$this->serve_documents(
			function () {
				return new WP_Error( 'http_request_failed', 'Connection refused' );
			}
		);

		$this->assertSame( 'recommended', $this->site_health->test_content_directory()['status'] );
		$this->assertCount( 6, $this->requested );
	}

	/**
	 * Refusals count only when the requests of the test reach the uploads directory.
	 * Something in front of the server may refuse them all.
	 */
	public function test_is_recommended_when_the_uploads_directory_does_not_answer() {
		$answers = array(
			$this->response( 403, 'Refused' ),
			$this->response( 404 ),
			$this->response( 200, 'Checking your browser' ),
			new WP_Error( 'http_request_failed', 'Connection refused' ),
		);
		foreach ( $answers as $answer ) {
			$this->serve(
				function () use ( $answer ) {
					return $answer;
				}
			);

			$this->assertSame( 'recommended', $this->site_health->test_content_directory()['status'] );
			$this->assertCount( 1, $this->requested );
		}
	}

	/**
	 * A page that answers in place of a file may repeat its address, and is not the file.
	 */
	public function test_a_page_that_repeats_the_address_is_not_the_file() {
		$this->serve_documents(
			function ( $path ) {
				return $this->response( 200, '<a href="/login?redirect_to=' . $path . '">Log in</a>' );
			}
		);
		$this->assertSame( 'recommended', $this->site_health->test_content_directory()['status'] );

		$this->serve(
			function ( $path, $url ) {
				return $this->response( 200, 'Not found: ' . $url );
			}
		);
		$this->assertSame( 'recommended', $this->site_health->test_content_directory()['status'] );
		$this->assertCount( 1, $this->requested );
	}

	/**
	 * Each state has a label of its own.
	 */
	public function test_labels_tell_the_states_apart() {
		$labels = array();
		foreach ( array( 200, 403, 500 ) as $code ) {
			$this->serve_documents(
				function ( $path ) use ( $code ) {
					return 200 === $code ? $this->file( $path ) : $this->response( $code );
				}
			);
			$labels[] = $this->site_health->test_content_directory()['label'];
		}

		$this->assertCount( 3, array_unique( array_filter( $labels ) ) );
	}

	/**
	 * The test asks for a text file of the uploads directory and for a document of each kind
	 * next to the unpacked packages, and none of them stays there.
	 */
	public function test_requests_a_document_of_each_kind_and_removes_the_files() {
		$this->serve_documents(
			function ( $path ) {
				$this->assertFileExists( $path );
				return $this->response( 403 );
			}
		);

		$this->site_health->test_content_directory();

		$uploads = wp_upload_dir();
		$this->assertCount( 6, $this->requested );
		$this->assertMatchesRegularExpression(
			'~^' . preg_quote( $uploads['baseurl'], '~' ) . '/exelearning-access-check-[0-9a-f-]{36}\.txt$~',
			$this->requested[0]
		);
		foreach ( array( 'html', 'htm', 'xhtml', 'svg', 'xml' ) as $index => $extension ) {
			$this->assertMatchesRegularExpression(
				'~^' . preg_quote( $uploads['baseurl'], '~' ) . '/exelearning/exelearning-access-check-[0-9a-f-]{36}\.' . $extension . '$~',
				$this->requested[ $index + 1 ]
			);
		}
		$this->assertSame( array(), glob( $uploads['basedir'] . '/exelearning-access-check-*' ) );
		$this->assertSame( array(), glob( $uploads['basedir'] . '/exelearning/exelearning-access-check-*' ) );
		$this->assertFileExists( $uploads['basedir'] . '/exelearning/.htaccess' );
	}

	/**
	 * A name of its own keeps a run apart from another one and from a cached answer.
	 */
	public function test_each_run_asks_for_names_of_its_own() {
		$requested = array();
		foreach ( array( 1, 2 ) as $run ) {
			$this->serve_documents(
				function () {
					return $this->response( 403 );
				}
			);
			$this->site_health->test_content_directory();
			$requested = array_merge( $requested, $this->requested );
		}

		$this->assertCount( 12, array_unique( $requested ) );
	}

	/**
	 * A redirect is followed to the place where the file would be.
	 */
	public function test_follows_redirects() {
		$this->serve_documents(
			function () {
				return $this->response( 403 );
			}
		);

		$this->site_health->test_content_directory();

		$this->assertGreaterThan( 0, $this->request_args['redirection'] );
	}
}
