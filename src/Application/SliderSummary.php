<?php
/**
 * Slider list data without draft or published documents.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Application;

final class SliderSummary {

	public function __construct(
		public readonly int $id,
		public readonly string $title,
		public readonly int $version,
		public readonly string $modified_gmt,
		public readonly ?int $published_version,
		public readonly ?string $published_gmt
	) {
	}

	public function status(): string {
		if ( null === $this->published_version ) {
			return 'unpublished';
		}
		return $this->published_version === $this->version ? 'published' : 'changed';
	}
}
