<?php
/**
 * Scoped cleanup for WordPress plugin deletion.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Infrastructure;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SW\Slider\Fonts\CatalogUpdater;
use SW\Slider\ImportExport\PrivateWorkspace;
use SW\Slider\Infrastructure\Updates\UpdateStore;
use SW\Slider\Plugin;
use wpdb;

final class Uninstall {
	public const OPTION = 'sws_delete_data_on_uninstall';

	public static function run(): void {
		global $wpdb;
		if ( ! is_multisite() && '1' === get_option( self::OPTION ) ) {
			ResourceGuard::run( $wpdb, static fn () => self::purge( $wpdb ) );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( Capabilities::ALL as $capability ) {
				$role->remove_cap( $capability );
			}
		}
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private static function purge( wpdb $db ): void {
		$workspace = new PrivateWorkspace( sys_get_temp_dir() );
		self::delete_uploads();
		$workspace->cleanup_orphans( true );

		// Query the exact types to include trashed records and let Core delete revisions and metadata.
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read each next batch after deletion.
			$ids = $db->get_col( $db->prepare( 'SELECT ID FROM %i WHERE post_type IN (%s,%s) ORDER BY ID LIMIT 200', $db->posts, PostTypes::SLIDER, PostTypes::FONT ) );
			foreach ( $ids as $id ) {
				if ( ! wp_delete_post( (int) $id, true ) ) {
					throw new RuntimeException( 'Plugin post deletion failed.' );
				}
			}
			self::check_query( $db );
		} while ( array() !== $ids );

		wp_unschedule_hook( WpFontJobs::HOOK );
		wp_unschedule_hook( WpPackageJobs::HOOK );
		wp_clear_scheduled_hook( \SW\Slider\Rest\PackageController::CLEANUP );
		ArtifactCleanup::unschedule();

		$exact = array( ArtifactCleanup::OPTION, CatalogUpdater::OPTION, Plugin::OFFLINE_OPTION, 'sws_verified_updates_migrated' );
		foreach ( $exact as $option ) {
			delete_option( $option );
			self::check_query( $db );
		}
		foreach ( array( UpdateStore::STATE, UpdateStore::LOCK ) as $option ) {
			delete_site_option( $option );
			self::check_query( $db );
		}

		// Restrict deletion to options whose generated job/session identifiers match their storage formats.
		$pattern = '^(sws_font_(job|cancel)_[0-9a-f-]{36}|sws_font_pending_[0-9a-f]{64}|_?sws_package_[0-9a-f]{32}|_sws_package_cancel_[0-9a-f]{32})$';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- teardown is rare and bypasses stale option caches.
		$names = $db->get_col( $db->prepare( 'SELECT option_name FROM %i WHERE option_name REGEXP %s', $db->options, $pattern ) );
		self::check_query( $db );
		foreach ( $names as $name ) {
			delete_option( (string) $name );
			self::check_query( $db );
		}

		delete_option( self::OPTION );
		self::check_query( $db );
	}

	private static function check_query( wpdb $db ): void {
		if ( '' !== $db->last_error ) {
			throw new RuntimeException( 'Plugin data cleanup failed.' );
		}
	}

	private static function delete_uploads(): void {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || '' === $uploads['basedir'] || ! path_is_absolute( $uploads['basedir'] ) ) {
			throw new RuntimeException( 'Invalid uploads directory.' );
		}
		$root = UploadPaths::base_dir();
		if ( is_link( $root ) || ( file_exists( $root ) && ! is_dir( $root ) ) ) {
			throw new RuntimeException( 'Invalid plugin uploads directory.' );
		}
		if ( ! is_dir( $root ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
		$entries    = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $entries as $entry ) {
			// The iterator never follows directory symlinks. Unlink them as leaves.
			if ( ! $filesystem->delete( $entry->getPathname(), false, $entry->isLink() || ! $entry->isDir() ? 'f' : 'd' ) ) {
				throw new RuntimeException( 'Plugin upload deletion failed.' );
			}
		}
		if ( ! $filesystem->rmdir( $root ) ) {
			throw new RuntimeException( 'Plugin uploads directory deletion failed.' );
		}
	}
}
