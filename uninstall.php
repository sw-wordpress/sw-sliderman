<?php
/**
 * Uninstall entry point.
 *
 * WordPress invokes this entry point after deactivation when deleting the plugin.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

try {
	require_once __DIR__ . '/vendor/autoload.php';
	\SW\Slider\Infrastructure\Uninstall::run();
} catch ( Throwable ) {
	( new \SW\Slider\Infrastructure\Translations( __DIR__ . '/languages' ) )->load();
	wp_die( esc_html__( 'SW Sliderman could not finish removing its data. Check the database and file permissions before trying again.', 'sw-sliderman' ) );
}
