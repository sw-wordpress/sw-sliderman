<?php
/**
 * Single-site uninstall preference, managed by the WordPress Settings API.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Admin;

use SW\Slider\Infrastructure\Uninstall;

final class DataSettings {
	public function register(): void {
		if ( ! is_multisite() ) {
			add_action( 'admin_init', array( $this, 'add_setting' ) );
		}
	}

	public function add_setting(): void {
		register_setting(
			'general',
			Uninstall::OPTION,
			array(
				'type'              => 'string',
				'default'           => '0',
				'sanitize_callback' => self::sanitize( ... ),
			)
		);
		add_settings_field(
			Uninstall::OPTION,
			__( 'SW Sliderman data', 'sw-sliderman' ),
			array( $this, 'render' ),
			'general',
			'default',
			array( 'label_for' => Uninstall::OPTION )
		);
	}

	public static function sanitize( mixed $value ): string {
		return '1' === $value ? '1' : '0';
	}

	public function render(): void {
		$name = esc_attr( Uninstall::OPTION );
		printf( '<input type="hidden" name="%s" value="0">', $name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		printf( '<input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s aria-describedby="%1$s-description">', $name, checked( '1', get_option( Uninstall::OPTION ), false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped name and core checkbox attribute.
		printf( '<p class="description" id="%s-description">', $name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		esc_html_e( 'Permanently delete all sliders, revisions, published layouts and local fonts when the plugin is deleted. Files in the WordPress Media Library are kept.', 'sw-sliderman' );
		echo '</p>';
	}
}
