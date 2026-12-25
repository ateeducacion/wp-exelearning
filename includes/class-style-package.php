<?php
/**
 * Style package (ZIP) validation, extraction and parsing.
 *
 * Holds the archive-handling logic for {@see ExeLearning_Styles_Service} so the
 * service class stays focused on registry/state management. All methods are
 * static and side-effect free except extraction, which only writes inside the
 * destination directory it is given.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning_Style_Package.
 */
class ExeLearning_Style_Package {

	/**
	 * File extensions allowed inside a style ZIP.
	 *
	 * @var string[]
	 */
	const ALLOWED_EXTENSIONS = array(
		'css',
		'js',
		'map',
		'svg',
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'ico',
		'xml',
		'json',
		'md',
		'txt',
		'html',
		'htm',
		'woff',
		'woff2',
		'ttf',
		'otf',
		'eot',
	);

	/**
	 * A style may unpack to this many times the allowed ZIP size.
	 *
	 * @var int
	 */
	const MAX_UNPACKED_RATIO = 5;

	/**
	 * Validate an uploaded style ZIP without extracting anywhere.
	 *
	 * @param string $zip_path Absolute path to the ZIP.
	 * @param int    $max_size Maximum allowed archive size in bytes.
	 * @return array{config: array<string,string>, prefix: string}|WP_Error
	 */
	public static function validate( $zip_path, $max_size ) {
		$precheck = self::precheck_archive( $zip_path, $max_size );
		if ( is_wp_error( $precheck ) ) {
			return $precheck;
		}

		$zip    = new ZipArchive();
		$opened = $zip->open( $zip_path, ZipArchive::CHECKCONS );
		if ( true !== $opened ) {
			return new WP_Error( 'zip_open_failed', __( 'The uploaded file is not a readable ZIP archive.', 'exelearning' ) );
		}

		$scan = self::scan_entries( $zip );
		if ( is_wp_error( $scan ) ) {
			$zip->close();
			return $scan;
		}

		$verify = self::verify_entries( $scan['entries'], $scan['prefix'], self::MAX_UNPACKED_RATIO * $max_size );
		if ( is_wp_error( $verify ) ) {
			$zip->close();
			return $verify;
		}

		// A config.xml takes a few KB. One over 64 KB is not read, so it is refused as invalid.
		$config_size = $zip->statName( $scan['config_path'] )['size'];
		$config_xml  = $config_size > 64 * KB_IN_BYTES ? '' : $zip->getFromName( $scan['config_path'] );
		$zip->close();
		if ( false === $config_xml ) {
			return new WP_Error( 'zip_config_unreadable', __( 'config.xml could not be read from the archive.', 'exelearning' ) );
		}

		$parsed = self::parse_config_xml( $config_xml );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		return array(
			'config' => $parsed,
			'prefix' => $scan['prefix'],
		);
	}

	/**
	 * Cheap pre-flight checks before opening the archive.
	 *
	 * @param string $zip_path Absolute path to the ZIP.
	 * @param int    $max_size Maximum allowed size in bytes.
	 * @return true|WP_Error
	 */
	private static function precheck_archive( $zip_path, $max_size ) {
		if ( ! file_exists( $zip_path ) || ! is_readable( $zip_path ) ) {
			return new WP_Error( 'zip_missing', __( 'Uploaded file is missing or unreadable.', 'exelearning' ) );
		}
		$size = filesize( $zip_path );
		if ( false === $size || $size <= 0 ) {
			return new WP_Error( 'zip_empty', __( 'Uploaded file is empty.', 'exelearning' ) );
		}
		if ( $size > $max_size ) {
			return new WP_Error(
				'zip_too_large',
				sprintf(
					/* translators: %s: human-readable maximum size. */
					__( 'Uploaded style exceeds the maximum allowed size of %s.', 'exelearning' ),
					size_format( $max_size )
				)
			);
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'The ZipArchive PHP extension is not available.', 'exelearning' ) );
		}
		return true;
	}

	/**
	 * Walk the archive collecting entries and locating config.xml.
	 *
	 * @param ZipArchive $zip Opened archive.
	 * @return array{entries: array<int,array{name:string,size:int}>, config_path: string, prefix: string}|WP_Error
	 */
	private static function scan_entries( $zip ) {
		$config_path = null;
		$prefix      = '';
		$entries     = array();

		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive built-in property.
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				return new WP_Error( 'zip_bad_entry', __( 'The ZIP archive contains unreadable entries.', 'exelearning' ) );
			}
			$name = (string) $stat['name'];

			if ( self::is_unsafe_entry( $name ) ) {
				return new WP_Error(
					'zip_unsafe_entry',
					sprintf(
						/* translators: %s: offending entry name. */
						__( 'Rejected unsafe archive entry: %s', 'exelearning' ),
						esc_html( $name )
					)
				);
			}

			$entries[] = array(
				'name' => $name,
				'size' => isset( $stat['size'] ) ? (int) $stat['size'] : 0,
			);

			if ( 'config.xml' === basename( $name ) ) {
				if ( null !== $config_path ) {
					return new WP_Error( 'zip_multiple_configs', __( 'The archive contains more than one config.xml.', 'exelearning' ) );
				}
				$config_path = $name;
				$dirname     = trim( str_replace( '\\', '/', dirname( $name ) ), '/' );
				$prefix      = ( '' === $dirname || '.' === $dirname ) ? '' : $dirname . '/';
			}
		}

		if ( null === $config_path ) {
			return new WP_Error( 'zip_missing_config', __( 'The style package is missing config.xml.', 'exelearning' ) );
		}

		return array(
			'entries'     => $entries,
			'config_path' => $config_path,
			'prefix'      => $prefix,
		);
	}

	/**
	 * Ensure every archive entry lives under the package prefix and has an
	 * allow-listed extension, so a malicious archive cannot escape the package,
	 * and that together they stay within the size limit.
	 *
	 * @param array<int,array{name:string,size:int}> $entries      Collected entries.
	 * @param string                                 $prefix       Shared prefix ('' for root).
	 * @param int                                    $max_unpacked Maximum total size once unpacked, in bytes.
	 * @return true|WP_Error
	 */
	private static function verify_entries( array $entries, $prefix, $max_unpacked ) {
		// Extraction writes at most the size each entry declares. A crafted entry can
		// declare a negative one, which would offset the others.
		$sizes = array_column( $entries, 'size' );
		if ( min( $sizes ) < 0 || array_sum( $sizes ) > $max_unpacked ) {
			return new WP_Error(
				'zip_too_large',
				sprintf(
					/* translators: %s: human-readable maximum size. */
					__( 'Uploaded style exceeds the maximum allowed size of %s.', 'exelearning' ),
					size_format( $max_unpacked )
				)
			);
		}

		foreach ( $entries as $entry ) {
			if ( '' !== $prefix && 0 !== strpos( $entry['name'], $prefix ) ) {
				return new WP_Error(
					'zip_mixed_roots',
					__( 'The archive must contain a single root folder or place all files at the root.', 'exelearning' )
				);
			}
			// Directory entries carry no file type; every file below is still checked.
			if ( '/' === substr( $entry['name'], -1 ) ) {
				continue;
			}
			if ( ! self::is_allowed_filename( $entry['name'] ) ) {
				return new WP_Error(
					'zip_bad_extension',
					sprintf(
						/* translators: %s: offending filename. */
						__( 'File type not allowed in style package: %s', 'exelearning' ),
						esc_html( $entry['name'] )
					)
				);
			}
		}
		return true;
	}

	/**
	 * Extract the archive's contents into $dest, optionally stripping $prefix.
	 *
	 * @param string $zip_path Source archive.
	 * @param string $dest     Destination directory (must exist and be writable).
	 * @param string $prefix   Shared archive prefix to strip; '' means none.
	 * @return true|WP_Error
	 */
	public static function extract_safely( $zip_path, $dest, $prefix ) {
		$zip    = new ZipArchive();
		$opened = $zip->open( $zip_path, ZipArchive::CHECKCONS );
		if ( true !== $opened ) {
			return new WP_Error( 'zip_open_failed', __( 'Failed to reopen ZIP archive.', 'exelearning' ) );
		}
		$dest_real = rtrim( wp_normalize_path( $dest ), '/' );
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive built-in property.
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}
			$name = (string) $stat['name'];
			if ( self::is_unsafe_entry( $name ) ) {
				$zip->close();
				return new WP_Error( 'zip_unsafe_entry', __( 'Refused unsafe archive entry during extraction.', 'exelearning' ) );
			}
			$relative = self::strip_prefix( $name, $prefix );
			if ( null === $relative ) {
				continue;
			}
			$result = self::write_entry( $zip, $i, $name, $relative, $dest_real );
			if ( is_wp_error( $result ) ) {
				$zip->close();
				return $result;
			}
		}
		$zip->close();
		return true;
	}

	/**
	 * Strip the shared prefix from an entry name.
	 *
	 * @param string $name   Raw entry name.
	 * @param string $prefix Shared prefix to strip ('' means none).
	 * @return string|null Relative path, or null if the entry is outside the prefix/empty.
	 */
	private static function strip_prefix( $name, $prefix ) {
		if ( '' === $prefix ) {
			return $name;
		}
		if ( 0 !== strpos( $name, $prefix ) ) {
			return null;
		}
		$relative = substr( $name, strlen( $prefix ) );
		return '' === $relative ? null : $relative;
	}

	/**
	 * Write a single archive entry to disk, guarding against traversal.
	 *
	 * @param ZipArchive $zip       Opened archive.
	 * @param int        $index     Entry index.
	 * @param string     $name      Raw entry name (trailing slash marks a directory).
	 * @param string     $relative  Prefix-stripped relative path.
	 * @param string     $dest_real Normalized destination root (no trailing slash).
	 * @return true|WP_Error
	 */
	private static function write_entry( $zip, $index, $name, $relative, $dest_real ) {
		$target = wp_normalize_path( $dest_real . '/' . ltrim( $relative, '/' ) );
		if ( 0 !== strpos( $target, $dest_real . '/' ) && $target !== $dest_real ) {
			return new WP_Error( 'zip_traversal', __( 'Refused path traversal during extraction.', 'exelearning' ) );
		}

		// Directory entry.
		if ( '/' === substr( $name, -1 ) ) {
			return wp_mkdir_p( $target )
				? true
				: new WP_Error( 'zip_mkdir_failed', __( 'Failed to create a directory from the archive.', 'exelearning' ) );
		}

		if ( ! wp_mkdir_p( dirname( $target ) ) ) {
			return new WP_Error( 'zip_mkdir_failed', __( 'Failed to create a directory from the archive.', 'exelearning' ) );
		}

		$contents = $zip->getFromIndex( $index );
		if ( false === $contents ) {
			return new WP_Error( 'zip_read_failed', __( 'Failed to read a file from the archive.', 'exelearning' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $target, $contents ) ) {
			return new WP_Error( 'zip_write_failed', __( 'Failed to write an extracted file.', 'exelearning' ) );
		}
		return true;
	}

	/**
	 * Flag entries that must never be extracted, with the same rule as courses.
	 *
	 * @param string $name Raw archive entry name.
	 * @return bool
	 */
	public static function is_unsafe_entry( $name ) {
		return ExeLearning_Elp_File_Service::is_unsafe_zip_entry( $name );
	}

	/**
	 * Whether a file inside the archive has an allow-listed extension and a name
	 * no server would run: styles are public, and some servers run "shell.php.css".
	 *
	 * Directory entries (trailing slash) are always allowed.
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	public static function is_allowed_filename( $name ) {
		if ( '' === $name || '/' === substr( $name, -1 ) ) {
			return false;
		}
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $ext ) {
			// Disallow extensionless files; style packages only need typed assets.
			return false;
		}
		return in_array( $ext, self::ALLOWED_EXTENSIONS, true )
			&& ! ExeLearning_Elp_File_Service::is_forbidden_archive_entry( $name );
	}

	/**
	 * Scan the extracted directory for available stylesheets.
	 *
	 * The editor prioritizes `style.css`; if that's present it's listed first.
	 *
	 * @param string $dir Directory to scan.
	 * @return string[] File names relative to $dir.
	 */
	public static function find_css_files( $dir ) {
		$dir = trailingslashit( $dir );
		$out = array();
		if ( file_exists( $dir . 'style.css' ) ) {
			$out[] = 'style.css';
		}
		$glob = glob( $dir . '*.css' );
		if ( is_array( $glob ) ) {
			foreach ( $glob as $file ) {
				$base = basename( $file );
				if ( ! in_array( $base, $out, true ) ) {
					$out[] = $base;
				}
			}
		}
		return $out;
	}

	/**
	 * Parse config.xml into a sanitized associative array.
	 *
	 * @param string $xml_source Raw XML source.
	 * @return array<string,string>|WP_Error
	 */
	public static function parse_config_xml( $xml_source ) {
		$xml = self::load_xml( $xml_source );
		if ( false === $xml ) {
			return new WP_Error( 'style_bad_xml', __( 'config.xml is not valid XML.', 'exelearning' ) );
		}

		$name = isset( $xml->name ) ? trim( (string) $xml->name ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'style_missing_name', __( 'config.xml must declare a <name> element.', 'exelearning' ) );
		}

		// Sanitize free-text fields: they are persisted in the registry option and
		// echoed back into admin AJAX responses / the editor bootstrap, so they
		// must not carry active markup.
		return array(
			'name'        => sanitize_title( $name ),
			'title'       => isset( $xml->title ) ? sanitize_text_field( (string) $xml->title ) : $name,
			'version'     => isset( $xml->version ) ? sanitize_text_field( (string) $xml->version ) : '',
			'author'      => isset( $xml->author ) ? sanitize_text_field( (string) $xml->author ) : '',
			'license'     => isset( $xml->license ) ? sanitize_text_field( (string) $xml->license ) : '',
			'description' => isset( $xml->description ) ? sanitize_text_field( (string) $xml->description ) : '',
		);
	}

	/**
	 * Safely load an XML string into SimpleXML with entity loading disabled.
	 *
	 * @param string $xml_source Raw XML source.
	 * @return SimpleXMLElement|false
	 */
	private static function load_xml( $xml_source ) {
		// Reject any DOCTYPE outright: it is the entry point for XXE (external
		// entity / file:// disclosure) and entity-expansion (billion laughs).
		// config.xml is a tiny flat document that never legitimately needs one.
		if ( preg_match( '/<!DOCTYPE/i', (string) $xml_source ) ) {
			return false;
		}

		// Nothing reads the parser's errors, so PHP does not need to store them.
		$prev_errors = libxml_use_internal_errors( false );
		$prev_entity = null;
		// On PHP < 8 also disable the external-entity loader as defense in depth.
		if ( function_exists( 'libxml_disable_entity_loader' ) && PHP_VERSION_ID < 80000 ) {
			// phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated -- Only invoked on PHP < 8 where it is not deprecated.
			$prev_entity = libxml_disable_entity_loader( true );
		}
		// LIBXML_NONET blocks network access. LIBXML_NOENT is intentionally NOT
		// set: it would turn ON entity substitution, which (combined with a
		// SYSTEM entity) enables local file disclosure.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The options do not cover the errors of xml:id.
		$xml = @simplexml_load_string( $xml_source, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		if ( null !== $prev_entity && function_exists( 'libxml_disable_entity_loader' ) ) {
			// phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated -- Only invoked on PHP < 8 where it is not deprecated.
			libxml_disable_entity_loader( $prev_entity );
		}
		libxml_use_internal_errors( $prev_errors );

		// Check the parsed document too, so the answer is the same in every encoding.
		// PHP can come without the DOM extension, and this also runs on the settings page.
		if ( false !== $xml && function_exists( 'dom_import_simplexml' ) && null !== dom_import_simplexml( $xml )->ownerDocument->doctype ) {
			return false;
		}

		return $xml;
	}

	/**
	 * Build the registry metadata entry for a newly installed style.
	 *
	 * @param array  $config    Parsed config.xml values.
	 * @param string $slug      Allocated slug.
	 * @param string $zip_path  Source archive (for checksum/size metadata).
	 * @param array  $css_files Discovered stylesheet filenames.
	 * @return array<string,mixed>
	 */
	public static function build_entry( array $config, $slug, $zip_path, array $css_files ) {
		// SHA-256 of the original archive so admins can spot identical reuploads.
		$checksum = @hash_file( 'sha256', $zip_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort metadata.
		$size     = @filesize( $zip_path );            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return array(
			'title'        => (string) ( $config['title'] ?? $slug ),
			'version'      => (string) ( $config['version'] ?? '' ),
			'author'       => (string) ( $config['author'] ?? '' ),
			'license'      => (string) ( $config['license'] ?? '' ),
			'description'  => (string) ( $config['description'] ?? '' ),
			'css_files'    => $css_files,
			'enabled'      => true,
			'installed_at' => gmdate( 'c' ),
			'checksum'     => is_string( $checksum ) ? 'sha256:' . $checksum : '',
			'size'         => is_int( $size ) ? $size : 0,
		);
	}
}
