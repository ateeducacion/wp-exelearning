<?php
/**
 * Stream an asset from a published package or an editor preview.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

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
		header( 'ETag: "' . $etag . '"' );
		header( 'Accept-Ranges: bytes' );
		if ( self::if_none_match_matches( self::request_header( 'HTTP_IF_NONE_MATCH' ), $etag ) ) {
			status_header( 304 );
			return;
		}

		$validator = self::request_header( 'HTTP_IF_RANGE' );
		$range     = null;
		if ( null === $validator || '"' . $etag . '"' === $validator ) {
			$range = self::parse_range( self::request_header( 'HTTP_RANGE' ), $total );
		}
		if ( 'unsatisfiable' === $range ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $total );
			return;
		}
		if ( is_array( $range ) ) {
			$length = $range['end'] - $range['start'] + 1;
			status_header( 206 );
			header( 'Content-Length: ' . $length );
			header( 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $total );
			self::stream_slice( $path, $range['start'], $length );
			return;
		}

		header( 'Content-Length: ' . $total );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream an already validated local file.
		readfile( $path );
	}

	/**
	 * Stream a byte window without loading the rest of the file.
	 *
	 * @param string $path   Absolute file path.
	 * @param int    $start  First byte to send.
	 * @param int    $length Number of bytes to send.
	 */
	private static function stream_slice( $path, $start, $length ) {
		// Use a local file handle so seeking never materializes the entire file.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return;
		}
		if ( 0 !== fseek( $handle, $start ) ) {
			fclose( $handle );
			return;
		}
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			$chunk = fread( $handle, (int) min( 131072, $remaining ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$remaining -= strlen( $chunk );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary capability payload.
		}
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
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
		if ( ! is_string( $header ) || '' === $header ) {
			return false;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$cleaned = trim( $candidate );
			$cleaned = preg_replace( '/^W\//i', '', $cleaned );
			$cleaned = trim( (string) $cleaned, '"' );
			if ( '*' === $cleaned || $cleaned === $etag ) {
				return true;
			}
		}
		return false;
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
		if ( ! is_string( $header ) || '' === trim( $header ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^bytes=(\d*)-(\d*)$/', trim( $header ), $matches ) ) {
			return null;
		}
		$raw_start = $matches[1];
		$raw_end   = $matches[2];
		if ( '' === $raw_start && '' === $raw_end ) {
			return null;
		}
		return '' === $raw_start
			? self::suffix_range( (int) $raw_end, $total )
			: self::offset_range( (int) $raw_start, $raw_end, $total );
	}

	/**
	 * Resolve a suffix range (`bytes=-N`): the last N bytes.
	 *
	 * @param int $suffix Requested suffix length.
	 * @param int $total  Entity size in bytes.
	 * @return array|string
	 */
	private static function suffix_range( $suffix, $total ) {
		if ( 0 === $suffix || 0 === $total ) {
			return 'unsatisfiable';
		}
		return array(
			'start' => max( 0, $total - $suffix ),
			'end'   => $total - 1,
		);
	}

	/**
	 * Resolve a range anchored at a first-byte-pos (`bytes=N-` or `bytes=N-M`).
	 *
	 * @param int    $start   First byte requested.
	 * @param string $raw_end Raw last-byte-pos, empty when open ended.
	 * @param int    $total   Entity size in bytes.
	 * @return array|string|null
	 */
	private static function offset_range( $start, $raw_end, $total ) {
		if ( '' !== $raw_end && (int) $raw_end < $start ) {
			// last-byte-pos below first-byte-pos is an invalid spec, so the header
			// is ignored and a full 200 is served rather than a 416.
			return null;
		}
		if ( $start >= $total ) {
			return 'unsatisfiable';
		}
		return array(
			'start' => $start,
			'end'   => '' === $raw_end ? $total - 1 : min( (int) $raw_end, $total - 1 ),
		);
	}
}
