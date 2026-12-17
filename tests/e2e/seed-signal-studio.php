<?php
/**
 * Import Signal Studio through the plugin's upload path. Run only on the tests site.
 *
 * @package Exelearning
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$source = dirname( __DIR__ ) . '/fixtures/preview-isolation.elpx';
$upload = wp_upload_dir();
$target = trailingslashit( $upload['path'] ) . wp_unique_filename( $upload['path'], 'signal-studio.elpx' );
if ( ! copy( $source, $target ) ) {
	WP_CLI::error( 'Cannot copy Signal Studio.' );
}

$result = apply_filters(
	'wp_handle_upload',
	array(
		'file' => $target,
		'url'  => trailingslashit( $upload['url'] ) . basename( $target ),
		'type' => 'application/zip',
	),
	'upload'
);
if ( isset( $result['error'] ) ) {
	WP_CLI::error( $result['error'] );
}

$id = wp_insert_attachment(
	array(
		'post_mime_type' => 'application/zip',
		'post_title'     => 'Signal Studio',
		'post_status'    => 'inherit',
	),
	$target,
	0,
	true
);
if ( is_wp_error( $id ) ) {
	WP_CLI::error( $id->get_error_message() );
}
$hash = get_post_meta( $id, '_exelearning_extracted', true );
if ( ! $hash || '1' !== get_post_meta( $id, '_exelearning_has_preview', true ) ) {
	WP_CLI::error( 'Signal Studio has no published viewer.' );
}

$preview = ExeLearning_Content_Proxy::get_proxy_url( $hash );
$block   = array(
	'attachmentId' => $id,
	'url'          => wp_get_attachment_url( $id ),
	'previewUrl'   => $preview,
	'title'        => 'Signal Studio',
	'hasPreview'   => true,
	'height'       => 650,
	'fullscreen'   => true,
);

$pages = array();
foreach ( array(
	'shortcode' => sprintf( '[exelearning id="%d" width="100%%" height="650" fullscreen="1"]', $id ),
	'block'     => sprintf( '<!-- wp:exelearning/elp-upload %s /-->', wp_json_encode( $block ) ),
) as $key => $content ) {
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Signal Studio ' . $key,
			'post_content' => $content,
		),
		true
	);
	if ( is_wp_error( $page ) ) {
		WP_CLI::error( $page->get_error_message() );
	}
	$pages[ $key ] = $page;
}

WP_CLI::line( 'EXE_SIGNAL:' . wp_json_encode( compact( 'id', 'hash', 'preview', 'pages' ) ) );
