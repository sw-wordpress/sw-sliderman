<?php
/**
 * Seed and verify a disposable WordPress installation through WP-CLI.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

use SW\Slider\Fonts\DownloadPolicy;
use SW\Slider\Fonts\FontCatalog;
use SW\Slider\Fonts\FontFaceParser;
use SW\Slider\Fonts\FontInstaller;
use SW\Slider\Fonts\FontIntegrity;
use SW\Slider\Fonts\GoogleFontsProvider;
use SW\Slider\Fonts\UploadsFontStorage;
use SW\Slider\Fonts\WpFontRepository;
use SW\Slider\Fonts\WpHttpClient;
use SW\Slider\ImportExport\DocumentResources;
use SW\Slider\ImportExport\PrivateWorkspace;
use SW\Slider\Infrastructure\UploadPaths;
use SW\Slider\Plugin;

function sws_restore_request( string $method, string $path, array $body = array() ): array {
	$request = new WP_REST_Request( $method, '/sw-sliderman/v1' . $path );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		WP_CLI::error( $method . ' ' . $path . ' failed: ' . wp_json_encode( $response->get_data() ) );
	}
	return $response->get_data();
}

function sws_restore_hash( string $path ): string {
	if ( ! is_file( $path ) ) {
		WP_CLI::error( 'Backup resource missing: ' . $path );
	}
	return hash_file( 'sha256', $path );
}

$sws_font_repo    = new WpFontRepository();
$sws_font_storage = new UploadsFontStorage();
// Use the bundled template and the same validated local-font import path as slider packages.
$sws_mode = getenv( 'SWS_RESTORE_MODE' );
if ( 'seed' === $sws_mode ) {
	update_option( Plugin::OFFLINE_OPTION, true );
	$sws_fixture   = dirname( __DIR__ ) . '/fixtures/fonts/';
	$sws_provider  = new GoogleFontsProvider( new WpHttpClient(), new DownloadPolicy( static fn (): array => array() ), new FontFaceParser() );
	$sws_installer = new FontInstaller( new FontCatalog( SWS_DIR . 'fonts/catalog.json' ), $sws_provider, $sws_font_repo, $sws_font_storage, static fn (): string => gmdate( 'Y-m-d H:i:s' ), true );
	$sws_font      = $sws_installer->import_file(
		array(
			'family'      => 'Lato',
			'weight'      => 400,
			'style'       => 'normal',
			'subset'      => 'latin',
			'licenseId'   => 'OFL-1.1',
			'licenseText' => file_get_contents( $sws_fixture . 'OFL-Lato.txt' ),
		),
		file_get_contents( $sws_fixture . 'lato-400-latin.woff2' )
	);
	$sws_id        = sws_restore_request( 'POST', '/templates/image-slider' )['id'];
	$sws_path      = '/sliders/' . $sws_id;
	$sws_detail    = sws_restore_request( 'GET', $sws_path );
	$sws_document  = $sws_detail['document'];
	$sws_document->settings->label = 'Backup rehearsal';
	$sws_document->fontRefs[] = (object) array(
		'id'             => 'local-font',
		'installationId' => $sws_font['id'],
		'weight'         => 400,
		'style'          => 'normal',
	);
	$sws_document->slides[0]->layers[0]->style->fontRef = 'local-font';
	$sws_saved = sws_restore_request( 'PUT', $sws_path, array( 'title' => 'Backup rehearsal', 'expectedVersion' => $sws_detail['version'], 'document' => $sws_document ) );
	sws_restore_request( 'POST', $sws_path . '/publish', array( 'version' => $sws_saved['version'] ) );
	$sws_document->slides[0]->layers[0]->name = 'Unpublished change';
	$sws_document->settings->label = 'Later draft';
	sws_restore_request( 'PUT', $sws_path, array( 'title' => 'Later draft', 'expectedVersion' => $sws_saved['version'], 'document' => $sws_document ) );
	WP_CLI::line( (string) $sws_id );
	return;
}

$sws_id = (int) getenv( 'SWS_RESTORE_SLIDER' );
if ( 'export' === $sws_mode ) {
	$sws_export = sws_restore_request( 'POST', '/packages/export', array( 'id' => $sws_id, 'includeFiles' => true ) );
	parse_str( wp_parse_url( $sws_export['url'], PHP_URL_QUERY ), $sws_query );
	$sws_workspace = new PrivateWorkspace( sys_get_temp_dir() );
	$sws_token     = $sws_query['token'];
	try {
		if ( ! copy( $sws_workspace->path( $sws_token ) . '/package.zip', getenv( 'SWS_RESTORE_PACKAGE' ) ) ) {
			WP_CLI::error( 'Could not copy the verified slider package fixture.' );
		}
	} finally {
		$sws_workspace->remove( $sws_token );
		delete_option( 'sws_package_' . $sws_token );
	}
	return;
}

$sws_detail    = sws_restore_request( 'GET', '/sliders/' . $sws_id );
$sws_published = json_decode( get_post_meta( $sws_id, '_sws_published', true ), true, 32, JSON_THROW_ON_ERROR );
$sws_css       = UploadPaths::path( $sws_published['stylesheet'] );
$sws_revisions = wp_get_post_revisions( $sws_id );
$sws_image_ids = DocumentResources::media_ids( $sws_detail['document'] );
$sws_font      = $sws_font_repo->find( $sws_published['fontInstallations'][0] );
$sws_html      = do_shortcode( $sws_detail['shortcode'] );
if ( ! $sws_css || ! $sws_image_ids || ! $sws_revisions || ! $sws_font || ! FontIntegrity::complete( $sws_font_storage, $sws_font )
	|| $sws_detail['version'] <= $sws_published['version'] || ! str_contains( $sws_html, 'data-sws-slider' )
	|| ! str_contains( $sws_html, 'Backup rehearsal' ) || str_contains( $sws_html, 'Later draft' ) ) {
	WP_CLI::error( 'Expected a published slider with a separate draft, revisions, media and a complete local font.' );
}
WP_CLI::line(
	wp_json_encode(
		array(
			'draft'     => $sws_detail['document'],
			'published' => $sws_published,
			'revisions' => wp_list_pluck( $sws_revisions, 'post_content' ),
			'images'    => array_map( static fn ( int $id ): string => sws_restore_hash( get_attached_file( $id ) ), $sws_image_ids ),
			'font'      => sws_restore_hash( UploadPaths::path( $sws_font['stylesheet'] ) ),
			'css'       => sws_restore_hash( $sws_css ),
		),
		JSON_THROW_ON_ERROR
	)
);
