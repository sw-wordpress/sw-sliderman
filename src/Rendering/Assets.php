<?php
/**
 * Frontend asset loading.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Rendering;

use SW\Slider\Application\PublishedSnapshot;
use SW\Slider\Domain\EffectCatalog;
use SW\Slider\Fonts\FontRepository;
use SW\Slider\Infrastructure\UploadPaths;

/**
 * Loads runtime, slider stylesheet and local font stylesheets only where a slider is rendered
 * (PLAN.md 11).
 *
 * Sliders found early (shortcode in the queried post) are prepared in `<head>`. For late
 * embeddings (templates, widgets) the styles are printed directly before the slider markup, so
 * the static first slide is never shown unstyled. Font URLs are built from the uploads base on
 * every request and are always same-origin files of this site; no external font host is used.
 */
final class Assets {

	public const RUNTIME = 'sws-runtime';
	public const EFFECTS = 'sws-effects';
	public const GPU     = 'sws-gpu';

	/** @var array<string, true> Style handles already printed or enqueued. */
	private array $used = array();
	/** @var array<string, list<string>> Handles resolved once per site and publication. */
	private array $prepared = array();
	/** @var list<array<string,mixed>> One conservative start-slide font preload. */
	private array $font_preloads = array();

	public function __construct(
		private readonly FontRepository $fonts,
		private readonly string $plugin_url,
		private readonly string $plugin_dir,
		private readonly string $version,
		private readonly ?EffectCatalog $effects = null
	) {
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_runtime' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_runtime' ), 5 );
		add_filter( 'wp_preload_resources', array( $this, 'preloads' ) );
	}

	public static function scope( PublishedSnapshot $snapshot ): string {
		return substr( $snapshot->document_hash, 0, 12 );
	}

	public static function slider_handle( PublishedSnapshot $snapshot ): string {
		return 'sws-slider-' . self::scope( $snapshot );
	}

	public function register_runtime(): void {
		if ( ! wp_script_is( self::RUNTIME, 'registered' ) ) {
			$this->prepared = array();
		}
		$version = $this->version;
		if ( is_readable( $this->plugin_dir . 'build/runtime/effects.js' ) ) {
			wp_register_script(
				self::EFFECTS,
				$this->plugin_url . 'build/runtime/effects.js',
				array(),
				$version,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
		if ( is_readable( $this->plugin_dir . 'build/gpu/gpu.js' ) ) {
			wp_register_script(
				self::GPU,
				$this->plugin_url . 'build/gpu/gpu.js',
				array(),
				$version,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
		wp_register_style( self::RUNTIME, $this->plugin_url . 'build/runtime/runtime.css', array(), $version );
		wp_register_script(
			self::RUNTIME,
			$this->plugin_url . 'build/runtime/runtime.js',
			array(),
			$version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * @param list<array<string,mixed>> $resources WordPress preload list.
	 * @return list<array<string,mixed>> */
	public function preloads( array $resources ): array {
		return array_merge( $resources, $this->font_preloads );
	}

	/**
	 * Slider IDs embedded by shortcode or block in post content (top-level and nested blocks).
	 *
	 * @param string $content Post content.
	 *
	 * @return list<int>
	 */
	public function embedded_ids( string $content ): array {
		$ids = array();
		if ( has_shortcode( $content, Shortcode::TAG ) ) {
			preg_match_all( '/' . get_shortcode_regex( array( Shortcode::TAG ) ) . '/', $content, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$attributes = shortcode_parse_atts( $match[3] );
				if ( isset( $attributes['id'] ) && ctype_digit( (string) $attributes['id'] ) ) {
					$ids[] = (int) $attributes['id'];
				}
			}
		}
		if ( has_block( Block::NAME, $content ) ) {
			$this->collect_block_ids( parse_blocks( $content ), $ids );
		}
		return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * @param array<int|string, mixed> $blocks Parsed blocks.
	 * @param list<int>                $ids    Collected IDs.
	 */
	private function collect_block_ids( array $blocks, array &$ids ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs = $block['attrs'] ?? null;
			if ( Block::NAME === ( $block['blockName'] ?? null ) && is_array( $attrs ) && is_int( $attrs['sliderId'] ?? null ) ) {
				$ids[] = $attrs['sliderId'];
			}
			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$this->collect_block_ids( $block['innerBlocks'], $ids );
			}
		}
	}

	/**
	 * Ensures every asset of a slider is loaded.
	 *
	 * @param array<string, mixed> $document Published document.
	 *
	 * @return string Style markup to print before the slider when `<head>` was already sent, else ''.
	 */
	public function use_slider( PublishedSnapshot $published, array $document ): string {
		$handles = $this->enqueue( $published, $document );
		if ( ! did_action( 'wp_head' ) || array() === $handles ) {
			return '';
		}
		ob_start();
		wp_print_styles( $handles );
		return (string) ob_get_clean();
	}

	/**
	 * Whether an enabled slide has a GPU effect layer of a registered type.
	 *
	 * @param array<string, mixed> $document Published document.
	 */
	private function uses_effects( array $document ): bool {
		if ( null === $this->effects ) {
			return false;
		}
		foreach ( $document['slides'] as $slide ) {
			if ( true !== $slide['enabled'] ) {
				continue;
			}
			foreach ( $slide['layers'] as $layer ) {
				if ( 'effect' === $layer['type'] && null !== $this->effects->find( (string) $layer['content']['effect'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Enqueues runtime, slider and font styles; returns the style handles not yet used.
	 *
	 * @param array<string, mixed> $document Published document.
	 *
	 * @return list<string>
	 */
	public function enqueue( PublishedSnapshot $published, array $document ): array {
		if ( ! wp_script_is( self::RUNTIME, 'registered' ) ) {
			$this->register_runtime();
		}
		$key = get_current_blog_id() . ':' . $published->document_hash;
		if ( isset( $this->prepared[ $key ] ) && $this->styles_registered( $this->prepared[ $key ] ) ) {
			return $this->enqueue_handles( $this->prepared[ $key ] );
		}
		foreach ( $document['slides'] as $slide ) {
			$effects = $slide['effects'] ?? array();
			if ( $slide['enabled'] && ( true === ( $effects['cinematic'] ?? false ) || true === ( $effects['lightSweep'] ?? false ) ) ) {
				// Add the dependency before footer printing, including sliders embedded late.
				$runtime = wp_scripts()->query( self::RUNTIME, 'registered' );
				if ( wp_script_is( self::EFFECTS, 'registered' ) && $runtime instanceof \_WP_Dependency && ! in_array( self::EFFECTS, $runtime->deps, true ) ) {
					$runtime->deps[] = self::EFFECTS;
				}
				break;
			}
		}
		if ( $this->uses_effects( $document ) ) {
			// The GPU platform is a separate lazy bundle that the runtime waits for only on effect pages.
			$runtime = wp_scripts()->query( self::RUNTIME, 'registered' );
			if ( wp_script_is( self::GPU, 'registered' ) && $runtime instanceof \_WP_Dependency && ! in_array( self::GPU, $runtime->deps, true ) ) {
				$runtime->deps[] = self::GPU;
			}
		}
		$handles = array( self::RUNTIME );

		$handle = self::slider_handle( $published );
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			// An artifact of another renderer version is never used: recalculation below is the safe fallback.
			$current = null === $published->stylesheet || CssArtifactBuilder::RENDERER_VERSION !== $published->renderer_version ? null : $published->stylesheet;
			$url     = null === $current ? null : UploadPaths::url( $current );
			$path    = null === $current ? null : UploadPaths::path( $current );
			if ( null !== $url && null !== $path && is_readable( $path ) ) {
				// Content-addressed, immutable file name: no version query string needed.
				wp_register_style( $handle, $url, array( self::RUNTIME ), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			} else {
				// Artifact missing (not writable, deleted, migrated site): safe recalculation.
				wp_register_style( $handle, false, array( self::RUNTIME ), $this->version );
				wp_add_inline_style( $handle, StyleSerializer::document_css( $document, self::scope( $published ) ) );
			}
		}
		$handles[] = $handle;

		$references = array_column( $document['fontRefs'], null, 'id' );
		$used_refs  = array();
		$first_ref  = null;
		foreach ( $document['slides'] as $slide ) {
			if ( ! $slide['enabled'] ) {
				continue;
			}
			foreach ( $slide['layers'] as $layer ) {
				if ( null !== $layer['style']['fontRef'] && 'image' !== $layer['type'] ) {
					$used_refs[ $layer['style']['fontRef'] ] = true;
				}
			}
			if ( null === $first_ref ) {
				foreach ( $slide['layers'] as $layer ) {
					if ( 'image' !== $layer['type'] && $layer['layout']['visible'] && null !== $layer['style']['fontRef'] ) {
						$first_ref = $layer['style']['fontRef'];
						break;
					}
				}
			}
			// Only the first enabled slide is eligible for preload.
			if ( null === $first_ref ) {
				$first_ref = '';
			}
		}
		foreach ( array_keys( $used_refs ) as $id ) {
			$ref          = $references[ $id ] ?? null;
			$installation = null === $ref ? null : $this->fonts->find( $ref['installationId'] );
			if ( null === $ref || null === $installation || null === UploadPaths::local_font_url( $installation['stylesheet'] ) ) {
				continue;
			}
			$variants    = array_values( array_filter( $installation['variants'], static fn ( array $variant ): bool => $variant['weight'] === $ref['weight'] && $variant['style'] === $ref['style'] ) );
			$font_handle = 'sws-font-' . $installation['id'] . '-' . $ref['weight'] . '-' . $ref['style'];
			if ( ! wp_style_is( $font_handle, 'registered' ) ) {
				$css = \SW\Slider\Fonts\LocalFontCss::build(
					'sws-' . $installation['id'],
					$variants,
					static function ( string $file ) use ( $installation ): ?string {
						$path = UploadPaths::path( $installation['directory'] . '/' . $file );
						return null !== $path && is_readable( $path ) ? UploadPaths::local_font_url( $installation['directory'] . '/' . $file ) : null;
					}
				);
				wp_register_style( $font_handle, false, array(), $this->version );
				wp_add_inline_style( $font_handle, $css );
			}
			$handles[] = $font_handle;
			if ( $id === $first_ref && array() === $this->font_preloads ) {
				foreach ( $variants as $variant ) {
					foreach ( $variant['files'] as $file ) {
						if ( 'latin' !== $file['subset'] ) {
							continue;
						}
						$url  = UploadPaths::local_font_url( $installation['directory'] . '/' . $file['file'] );
						$path = UploadPaths::path( $installation['directory'] . '/' . $file['file'] );
						if ( null !== $url && null !== $path && is_readable( $path ) ) {
							$this->font_preloads[] = array(
								'href'        => $url,
								'as'          => 'font',
								'type'        => 'font/woff2',
								'crossorigin' => 'anonymous',
							);
							break 2;
						}
					}
				}
			}
		}

		$this->prepared[ $key ] = $handles;
		return $this->enqueue_handles( $handles );
	}

	/** @param list<string> $handles Previously resolved styles. */
	private function styles_registered( array $handles ): bool {
		foreach ( $handles as $handle ) {
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				unset( $this->used[ $handle ] );
				return false;
			}
		}
		return true;
	}

	/**
	 * @param list<string> $handles Styles in dependency order.
	 * @return list<string>
	 */
	private function enqueue_handles( array $handles ): array {
		wp_enqueue_script( self::RUNTIME );
		$new = array();
		foreach ( $handles as $style ) {
			wp_enqueue_style( $style );
			if ( ! isset( $this->used[ $style ] ) ) {
				$this->used[ $style ] = true;
				$new[]                = $style;
			}
		}
		return $new;
	}
}
