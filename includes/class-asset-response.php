<?php
/**
 * Stream an asset from a published package or an editor preview.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

use ExeLearningWP\ContentDelivery\AssetResponse;

require_once __DIR__ . '/vendor/content-delivery/AssetResponse.php';

/** Byte serving for validated local files, after the caller sets the content policy. */
class ExeLearning_Asset_Response {

	/**
	 * Send the file or a single range. Never apply this to rewritten HTML or CSS.
	 *
	 * @param string $path  Absolute file path.
	 * @param int    $total File size.
	 * @param string $etag  Entity tag without quotes.
	 */
	public static function send( $path, $total, $etag ) {
		$plan = AssetResponse::plan(
			$total,
			$etag,
			self::request_header( 'HTTP_RANGE' ),
			self::request_header( 'HTTP_IF_NONE_MATCH' ),
			self::request_header( 'HTTP_IF_RANGE' ),
			'HEAD' === self::request_header( 'REQUEST_METHOD' )
		);
		foreach ( $plan['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( 200 !== $plan['status'] ) {
			status_header( $plan['status'] );
		}
		// PHP can buffer an entire memory-mapped file in one write, even with output_buffering=4096.
		if ( 'cli' !== PHP_SAPI ) {
			$buffer = ob_get_status();
			while ( $buffer && ( $buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				ob_end_clean();
				$buffer = ob_get_status();
			}
		}
		AssetResponse::stream( $path, $plan );
	}

	/**
	 * Read a request header from the server superglobal.
	 *
	 * @param string $key Superglobal key, e.g. HTTP_RANGE.
	 * @return string|null
	 */
	private static function request_header( $key ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared literally, never echoed.
		$value = isset( $_SERVER[ $key ] ) ? wp_unslash( $_SERVER[ $key ] ) : null;
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Loose If-None-Match evaluation: any listed entity tag (or `*`) matches.
	 *
	 * @param string|null $header Raw If-None-Match value.
	 * @param string      $etag   Entity tag without quotes.
	 * @return bool
	 */
	public static function if_none_match_matches( $header, $etag ) {
		return AssetResponse::matches( $header, $etag );
	}

	/**
	 * Parse a single HTTP byte range against a known size.
	 *
	 * Three outcomes, matching the serving contract:
	 *  - null: no Range, or one this server does not honour as a partial request
	 *    (a non-bytes unit, a multi-range list, garbage, or a syntactically
	 *    INVALID spec such as `bytes=5-2`). All are ignored and answered with a
	 *    normal 200, never a 416.
	 *  - 'unsatisfiable': a VALID single range that cannot be met, i.e. a
	 *    first-byte-pos at or past EOF or a zero-length suffix. Only this is 416.
	 *  - array{start:int,end:int}: an inclusive, satisfiable window (206).
	 *
	 * @param string|null $header Raw Range header value.
	 * @param int         $total  Entity size in bytes.
	 * @return array|string|null
	 */
	public static function parse_range( $header, $total ) {
		return AssetResponse::range( $header, $total );
	}
}
