<?php
/**
 * The uninstall preference and its effect on WordPress data and uploads.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

use SW\Slider\Admin\DataSettings;
use SW\Slider\Infrastructure\Capabilities;
use SW\Slider\Infrastructure\Lifecycle;
use SW\Slider\Infrastructure\PostTypes;
use SW\Slider\Infrastructure\SliderWriteScope;
use SW\Slider\Infrastructure\Uninstall;
use SW\Slider\Infrastructure\UploadPaths;

final class DataLifecycleTest extends WP_UnitTestCase {
	public function test_only_the_explicit_checkbox_value_arms_deletion(): void {
		$this->assertSame( '1', DataSettings::sanitize( '1' ) );
		foreach ( array( '0', 'yes', true, 1, null, array( '1' ) ) as $value ) {
			$this->assertSame( '0', DataSettings::sanitize( $value ) );
		}
		( new DataSettings() )->add_setting();
		$this->assertSame( '0', get_option( Uninstall::OPTION ) );
		$this->assertFalse( get_registered_settings()[ Uninstall::OPTION ]['show_in_rest'] );
		ob_start();
		( new DataSettings() )->render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'type="checkbox"', $html );
		$this->assertStringNotContainsString( "checked='checked'", $html );
		update_option( Uninstall::OPTION, '1' );
		ob_start();
		( new DataSettings() )->render();
		$this->assertStringContainsString( "checked='checked'", ob_get_clean() );
		unregister_setting( 'general', Uninstall::OPTION );
	}

	public function test_deactivation_and_uninstall_preserve_data_by_default_and_purge_deletes_only_owned_data(): void {
		$uploads = sys_get_temp_dir() . '/sws-lifecycle-' . wp_generate_uuid4();
		$filter  = static function ( array $paths ) use ( $uploads ): array {
			$paths['basedir'] = $uploads;
			return $paths;
		};
		add_filter( 'upload_dir', $filter );
		$file   = UploadPaths::base_dir() . '/artifacts/fixture.css';
		$other  = $uploads . '/keep.txt';
		$staged = new \SW\Slider\ImportExport\PrivateWorkspace( sys_get_temp_dir() );
		$token  = $staged->create();
		try {
			Lifecycle::activate();
			$slider   = SliderWriteScope::run( static fn () => self::factory()->post->create( array( 'post_type' => PostTypes::SLIDER, 'post_content' => '{"fixture":true}' ) ) );
			$revision = _wp_put_post_revision( $slider );
			$trashed  = SliderWriteScope::run( static fn () => self::factory()->post->create( array( 'post_type' => PostTypes::SLIDER, 'post_status' => 'trash' ) ) );
			$font     = self::factory()->post->create( array( 'post_type' => PostTypes::FONT ) );
			$media    = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
			update_post_meta( $slider, '_sws_published', 'snapshot' );
			update_option( 'sws_package_' . $token, array( 'mode' => 'import' ) );
			update_option( 'sws_package_other_plugin', 'keep' );
			wp_schedule_single_event( time() + 60, \SW\Slider\Infrastructure\WpFontJobs::HOOK, array( 'test' ) );
			UploadPaths::ensure_dir( dirname( $file ) );
			file_put_contents( $file, 'published' );
			file_put_contents( $other, 'keep' );
			file_put_contents( $staged->path( $token ) . '/package.zip', 'private data' );
			symlink( $uploads, dirname( $file ) . '/external' );

			update_option( Uninstall::OPTION, '1' );
			Lifecycle::deactivate();
			$this->assertNotNull( get_post( $slider ) );
			$this->assertFileExists( $file );
			delete_option( Uninstall::OPTION );
			Uninstall::run();
			foreach ( array( $slider, $revision, $trashed, $font ) as $id ) {
				$this->assertNotNull( get_post( $id ) );
			}
			$this->assertSame( 'snapshot', get_post_meta( $slider, '_sws_published', true ) );
			$this->assertFileExists( $file );
			$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::IMPORT ) );

			update_option( Uninstall::OPTION, '1' );
			Uninstall::run();
			foreach ( array( $slider, $revision, $trashed, $font ) as $id ) {
				$this->assertNull( get_post( $id ) );
			}
			$this->assertFileDoesNotExist( $file );
			$this->assertDirectoryDoesNotExist( $staged->path( $token ) );
			$this->assertFileExists( $other );
			$this->assertNotNull( get_post( $media ) );
			$this->assertFalse( get_option( 'sws_package_' . $token ) );
			$this->assertSame( 'keep', get_option( 'sws_package_other_plugin' ) );
			$this->assertFalse( get_option( Uninstall::OPTION ) );
			$this->assertFalse( wp_next_scheduled( \SW\Slider\Infrastructure\WpFontJobs::HOOK, array( 'test' ) ) );
		} finally {
			remove_filter( 'upload_dir', $filter );
			$staged->remove( $token );
			$this->rmdir( $uploads );
		}
	}

	public function test_multisite_keeps_data_even_with_an_old_single_site_opt_in(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires the multisite test configuration.' );
		}
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		try {
			$slider = SliderWriteScope::run( static fn () => self::factory()->post->create( array( 'post_type' => PostTypes::SLIDER ) ) );
			update_option( Uninstall::OPTION, '1' );
			Uninstall::run();
			$this->assertNotNull( get_post( $slider ) );
			$this->assertSame( '1', get_option( Uninstall::OPTION ) );
		} finally {
			restore_current_blog();
		}
	}
}
