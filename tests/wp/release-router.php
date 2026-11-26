<?php
/**
 * Pretty permalinks for the disposable PHP development server.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

$sws_root = $_SERVER['DOCUMENT_ROOT'];
$sws_path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( is_string( $sws_path ) && is_file( $sws_root . rawurldecode( $sws_path ) ) ) {
	return false;
}
require $sws_root . '/index.php';
