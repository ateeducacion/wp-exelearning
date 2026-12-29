<?php
/**
 * Site Health test for the directory of unpacked packages.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning_Site_Health.
 *
 * The pages of a package are meant to reach a browser through the content
 * proxy only. An `.htaccess` in the uploads directory refuses them anywhere
 * else, and a web server that does not read `.htaccess` files hands them out.
 * This asks the server for files in that directory and reports what it does.
 */
class ExeLearning_Site_Health {

	/**
	 * Kinds of file a browser opens as a document. The test asks for one of each,
	 * because a server may hand out some by itself and leave the rest to another.
	 */
	const DOCUMENTS = array( 'html', 'htm', 'xhtml', 'svg', 'xml' );

	/**
	 * Where the README explains the rule a server needs.
	 */
	const HELP_URL = 'https://github.com/exelearning/wp-exelearning#servers-that-ignore-htaccess';

	/**
	 * Adds the test to the ones Site Health runs.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_test( $tests ) {
		$tests['direct']['exelearning_content_directory'] = array(
			'label'     => __( 'eXeLearning content directory', 'exelearning' ),
			'test'      => array( $this, 'test_content_directory' ),
			// The test writes in the uploads directory, which is for the web server to do.
			'skip_cron' => true,
		);
		return $tests;
	}

	/**
	 * Reports whether the web server serves the documents of the content directory.
	 *
	 * @return array Site Health result.
	 */
	public function test_content_directory() {
		$result = array(
			'label'       => __( 'Unpacked eXeLearning packages are not served directly', 'exelearning' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'exelearning' ),
				'color' => 'blue',
			),
			'description' => sprintf(
				'<p>%s</p>',
				esc_html__( 'The pages of an eXeLearning package should only be reachable through the plugin, which sends them with the headers that keep them apart from this site.', 'exelearning' )
			),
			'actions'     => '',
			'test'        => 'exelearning_content_directory',
		);

		$served = $this->files_are_served();
		if ( false === $served ) {
			return $result;
		}

		$result['actions'] = sprintf(
			'<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( self::HELP_URL ),
			esc_html__( 'How to block direct access', 'exelearning' )
		);
		if ( null === $served ) {
			$result['status'] = 'recommended';
			$result['label']  = __( 'Direct access to unpacked eXeLearning packages could not be checked', 'exelearning' );
			return $result;
		}

		$result['status']       = 'critical';
		$result['label']        = __( 'Unpacked eXeLearning packages are served directly', 'exelearning' );
		$result['description'] .= sprintf(
			'<p>%s</p>',
			esc_html__( 'This web server ignores the access rules the plugin writes in its uploads directory. Block direct access to that directory in the server configuration.', 'exelearning' )
		);
		return $result;
	}

	/**
	 * Asks the server for a document of each kind next to the unpacked packages.
	 *
	 * @return bool|null True when the server returned one, false when it refused them all,
	 *                   null when its answers do not tell.
	 */
	private function files_are_served() {
		$uploads   = wp_upload_dir();
		$directory = trailingslashit( $uploads['basedir'] );
		$address   = trailingslashit( $uploads['baseurl'] );
		if ( ! wp_mkdir_p( $directory . 'exelearning' ) ) {
			return null;
		}
		ExeLearning_Elp_Upload_Handler::write_security_htaccess();

		// Something in front of the server may refuse every request of the test. A refusal
		// counts only when a file that no rule of the plugin covers arrives.
		if ( true !== $this->fetch( $directory, $address, 'txt' ) ) {
			return null;
		}

		$refused = true;
		foreach ( self::DOCUMENTS as $extension ) {
			$answer = $this->fetch( $directory . 'exelearning/', $address . 'exelearning/', $extension );
			if ( true === $answer ) {
				return true;
			}
			// A login, an error, a page in place of the document or no answer tell nothing
			// about it, and the server may still hand out another kind.
			$refused = $refused && ( 403 === $answer || 404 === $answer );
		}
		return $refused ? false : null;
	}

	/**
	 * Writes a file, asks the server for it and removes it.
	 *
	 * @param string $directory Directory of the file, with a trailing slash.
	 * @param string $address   Address of that directory, with a trailing slash.
	 * @param string $extension Extension of the file.
	 * @return true|int True when the server returned the file, or else the status code of
	 *                  its answer, 0 when there was none.
	 */
	private function fetch( $directory, $address, $extension ) {
		// A name of its own keeps this run apart from another one and from the answer a cache holds.
		$name = 'exelearning-access-check-' . wp_generate_uuid4() . '.' . $extension;
		// A page that answers in place of the file may repeat its name, and does not know its content.
		$content = wp_generate_uuid4();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( ! wp_is_writable( $directory ) || false === file_put_contents( $directory . $name, $content ) ) {
			return 0;
		}
		$response = wp_remote_get(
			$address . $name,
			array(
				'timeout'   => 5,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		wp_delete_file( $directory . $name );

		$code = (int) wp_remote_retrieve_response_code( $response );
		return 200 === $code && str_contains( wp_remote_retrieve_body( $response ), $content ) ? true : $code;
	}
}
