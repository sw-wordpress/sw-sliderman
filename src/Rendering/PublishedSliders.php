<?php
/**
 * Request-local published documents shared by head preparation and rendering.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Rendering;

use SW\Slider\Application\PublishedSnapshot;
use SW\Slider\Application\SliderRepository;
use SW\Slider\Domain\CanonicalJson;
use SW\Slider\Domain\DocumentValidator;

/**
 * Cache validated data only. Markup, editor diagnostics and private previews stay per call.
 *
 * @phpstan-type Publication array{title:string, snapshot:?PublishedSnapshot, document:?array<string,mixed>}
 */
final class PublishedSliders {

	/** @var array<int, array<int, Publication>> */
	private array $entries = array();

	public function __construct(
		private readonly SliderRepository $repository,
		private readonly DocumentValidator $validator
	) {
	}

	public function register(): void {
		add_action( 'clean_post_cache', array( $this, 'forget' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'forget_meta' ), 10, 2 );
		}
	}

	public function forget_meta( mixed $meta_ids, int $post_id ): void {
		$this->forget( $post_id );
	}

	public function forget( int $post_id ): void {
		unset( $this->entries[ get_current_blog_id() ][ $post_id ] );
	}

	/** @return array<string,mixed>|null Validated document with only enabled slides. */
	public function validated_document( string $json ): ?array {
		if ( array() !== $this->validator->validate_json( $json ) ) {
			return null;
		}
		$document           = CanonicalJson::decode_assoc( $json );
		$document['slides'] = array_values( array_filter( $document['slides'], static fn ( array $slide ): bool => $slide['enabled'] ) );
		return $document;
	}

	/** @return Publication|null */
	public function find( int $id ): ?array {
		$site   = get_current_blog_id();
		$cached = $this->entries[ $site ][ $id ] ?? null;
		// If WordPress discarded the stylesheet, recheck the artifact and renderer version together.
		if ( null !== $cached ) {
			$snapshot = $cached['snapshot'];
			if ( null === $snapshot || empty( $cached['document']['slides'] ) || wp_style_is( Assets::slider_handle( $snapshot ), 'registered' ) ) {
				return $cached;
			}
			$this->forget( $id );
		}
		$row = $this->repository->find_public( $id );
		if ( null === $row ) {
			return null;
		}
		$snapshot                      = $row['snapshot'];
		$this->entries[ $site ][ $id ] = $row + array(
			'document' => null === $snapshot ? null : $this->validated_document( $snapshot->document_json ),
		);
		return $this->entries[ $site ][ $id ];
	}
}
