<?php
/**
 * Safety checks for an uploaded preview ZIP.
 *
 * @package ExeLearning
 */

defined( 'ABSPATH' ) || exit;

use ExeLearningWP\ContentDelivery\PreviewArchive;

require_once __DIR__ . '/vendor/content-delivery/PreviewArchive.php';

/** Keep WordPress metadata and server configuration out of the preview tree. */
class ExeLearning_Preview_Zip_Inspector {
	/**
	 * Extract into the store's private staging directory.
	 *
	 * @param string $path      Local ZIP path.
	 * @param string $target    Empty directory.
	 * @param int    $max_files Entry limit.
	 * @param int    $max_bytes Uncompressed byte limit.
	 * @return true|WP_Error
	 */
	public static function extract( $path, $target, $max_files, $max_bytes ) {
		$error = PreviewArchive::extract(
			$path,
			$target,
			$max_files,
			$max_bytes,
			static function ( $name ) {
				return ! self::reserved_path( $name ) && ! ExeLearning_Elp_File_Service::is_forbidden_archive_entry( $name );
			}
		);
		switch ( $error ) {
			case null:
				return true;
			case 'too_many_entries':
			case 'too_large':
				return new WP_Error( 'preview_too_large', 'Preview ZIP exceeds the site limits.' );
			case 'invalid_entry':
				return new WP_Error( 'invalid_preview_path', 'Unsafe preview ZIP path.' );
			case 'missing_index':
				return new WP_Error( 'invalid_preview_zip', 'Preview ZIP must contain index.html.' );
			default:
				return new WP_Error( 'invalid_preview_zip', 'Preview ZIP could not be extracted.' );
		}
	}

	/**
	 * Test a read from an existing snapshot. Unix snapshots may predate the ban on question marks.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	public static function safe_path( $path ) {
		$allow_question_mark = '/' === DIRECTORY_SEPARATOR;
		return PreviewArchive::safePath( $path, $allow_question_mark );
	}

	/**
	 * Check whether a path is private metadata.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	public static function reserved_path( $path ) {
		return in_array( strtolower( explode( '/', $path, 2 )[0] ), array( '.metadata.json', '.accessed' ), true );
	}
}
