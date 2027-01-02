<?php
/**
 * Stream an asset from a published package.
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
		if ( ! AssetResponse::stream( $path, $plan ) ) {
			// WordPress only sends the status if headers are still mutable. Never append text to a partial file.
			if ( ! headers_sent() ) {
				foreach ( array_keys( $plan['headers'] ) as $name ) {
					header_remove( $name );
				}
				header( 'Cache-Control: no-store' );
			}
			status_header( 500 );
		}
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
}
