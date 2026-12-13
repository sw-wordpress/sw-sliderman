<?php
/**
 * Server-side validation of slider documents.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider\Domain;

use stdClass;

/**
 * Validates a decoded slider document (schema v1) independently of the browser.
 *
 * Mirrors assets/shared/validate.ts rule by rule: both report the same set of issues for every
 * fixture in tests/fixtures/documents. The input must be decoded with objects preserved
 * (`json_decode( $json, false )`), otherwise `{}` and `[]` cannot be told apart.
 *
 * A wrongly typed value is reported once and not inspected further; unknown keys are reported
 * individually (server-side allowlist, PLAN.md 13).
 */
final class DocumentValidator {

	public const SCHEMA_VERSION = 1;

	public const ID_PATTERN    = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';
	public const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/D';
	public const LINK_PATTERN  = '~^(?:https?://[^\x00-\x20\x7F<>"]+|mailto:[^\x00-\x20\x7F<>"]+|tel:[0-9+().\- ]+|/(?!/)[^\x00-\x20\x7F<>"]*|#[^\x00-\x20\x7F<>"]*)$~iD';

	private const TEXT_ENTRANCES      = array( 'typewriter', 'typewriter-natural', 'chars-fly', 'chars-wave', 'chars-pop' );
	private const ANIMATION_PRESETS   = array( 'none', 'fade', 'slide-up', 'slide-down', 'slide-left', 'slide-right', 'zoom-in', 'zoom-out', 'rotate', 'reveal-left', 'reveal-circle' );
	private const EASINGS             = array( 'linear', 'ease', 'ease-in', 'ease-out', 'ease-in-out' );
	private const TEXT_TAGS           = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div' );
	private const LAYOUT_KEYS         = array( 'x', 'y', 'width', 'height', 'anchorX', 'anchorY', 'rotation', 'visible' );
	private const STYLE_KEYS          = array( 'fontRef', 'fontSize', 'lineHeight', 'letterSpacing', 'color', 'textAlign', 'backgroundColor', 'borderRadius', 'paddingX', 'paddingY', 'opacity' );
	private const BUTTON_STATE_KEYS   = array( 'hoverBackgroundColor', 'hoverColor', 'focusOutlineColor' );
	private const SHAPE_KINDS         = array( 'rectangle', 'circle' );
	private const LAYER_TYPES         = array( 'text', 'image', 'button', 'shape', 'effect' );
	private const EFFECT_QUALITY      = array( 'auto', 'low', 'medium', 'high', 'ultra' );
	private const EFFECT_TYPE_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*(?:\/[a-z][a-z0-9]*(?:-[a-z0-9]+)*)?$/D';
	private const OPTIONAL_STYLE_KEYS = array( 'borderWidth', 'borderColor', 'shadowX', 'shadowY', 'shadowBlur', 'shadowColor', 'shadowOpacity' );
	private const PHASE_KEYS          = array( 'preset', 'startMs', 'durationMs', 'easing', 'distance' );

	/** Style keys that may be overridden per breakpoint (types.ts OVERRIDABLE_STYLE_KEYS). */
	public const OVERRIDABLE_STYLE_KEYS = array( 'fontSize', 'lineHeight', 'letterSpacing', 'textAlign', 'paddingX', 'paddingY' );

	/**
	 * Collected issues of the current run.
	 *
	 * @var list<ValidationIssue>
	 */
	private array $issues = array();

	/**
	 * Document-wide slide/layer IDs seen so far.
	 *
	 * @var array<string, true>
	 */
	private array $ids = array();

	/**
	 * @param EffectCatalog|null $effects Registered effect types. Without a catalog, effect parameters
	 *                                    are only bounded, not checked against a schema.
	 */
	public function __construct( private readonly ?EffectCatalog $effects = null ) {
	}

	/**
	 * Validates a decoded document.
	 *
	 * @param mixed $document Result of `json_decode( $json, false )`.
	 * @return list<ValidationIssue> Empty when the document is valid.
	 */
	public function validate( mixed $document ): array {
		$this->issues = array();
		$this->ids    = array();

		if ( $document instanceof stdClass && property_exists( $document, 'schemaVersion' ) && ! $this->is_schema_version( $document->schemaVersion ) ) {
			// Unknown (newer or older) versions are never inspected or silently converted.
			return array( new ValidationIssue( '/schemaVersion', 'schema_version' ) );
		}

		$doc = $this->object( $document, '', array( 'schemaVersion', 'id', 'settings', 'breakpoints', 'fontRefs', 'slides' ) );
		if ( null !== $doc ) {
			$this->id( $doc, 'id', '', false );
			if ( property_exists( $doc, 'settings' ) ) {
				$this->validate_settings( $doc->settings, '/settings' );
			}
			if ( property_exists( $doc, 'breakpoints' ) ) {
				$this->validate_breakpoints( $doc->breakpoints, '/breakpoints' );
			}
			$font_refs = $this->validate_font_refs( $doc );
			foreach ( $this->list_of( $doc, 'slides', '', 1, Limits::SLIDES ) as $index => $slide ) {
				$this->validate_slide( $slide, '/slides/' . $index, $font_refs );
			}
		}

		if ( array() === $this->issues && strlen( CanonicalJson::encode( $document ) ) > Limits::DOCUMENT_BYTES ) {
			return array( new ValidationIssue( '', 'too_large' ) );
		}

		return $this->issues;
	}

	/**
	 * Decodes a JSON string and validates it.
	 *
	 * @param string $json Raw JSON.
	 * @return list<ValidationIssue>
	 */
	public function validate_json( string $json ): array {
		if ( strlen( $json ) > Limits::DOCUMENT_BYTES ) {
			return array( new ValidationIssue( '', 'too_large' ) );
		}
		$decoded = json_decode( $json, false, 64 );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return array( new ValidationIssue( '', 'json' ) );
		}
		return $this->validate( $decoded );
	}

	private function is_schema_version( mixed $value ): bool {
		return self::SCHEMA_VERSION === $value || ( is_float( $value ) && (float) self::SCHEMA_VERSION === $value );
	}

	private function add( string $path, string $code ): void {
		$this->issues[] = new ValidationIssue( $path, $code );
	}

	/**
	 * Checks that a value is an object with the required keys and no keys outside the allowlist.
	 *
	 * @param mixed        $value    Value to check.
	 * @param string       $path     JSON pointer of the value.
	 * @param list<string> $required Required keys.
	 * @param list<string> $optional Optional keys.
	 */
	private function object( mixed $value, string $path, array $required, array $optional = array() ): ?stdClass {
		if ( ! $value instanceof stdClass ) {
			$this->add( $path, 'type' );
			return null;
		}
		foreach ( $required as $key ) {
			if ( ! property_exists( $value, $key ) ) {
				$this->add( $path . '/' . $key, 'required' );
			}
		}
		foreach ( array_keys( get_object_vars( $value ) ) as $key ) {
			$key = (string) $key;
			if ( ! in_array( $key, $required, true ) && ! in_array( $key, $optional, true ) ) {
				$this->add( $path . '/' . $key, 'unknown_key' );
			}
		}
		return $value;
	}

	private function str( stdClass $obj, string $key, string $path, int $min, int $max ): void {
		if ( ! property_exists( $obj, $key ) ) {
			return;
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( ! is_string( $value ) ) {
			$this->add( $at, 'type' );
			return;
		}
		$length = mb_strlen( $value, 'UTF-8' );
		if ( $length < $min || $length > $max ) {
			$this->add( $at, 'length' );
		}
	}

	private function bool( stdClass $obj, string $key, string $path ): void {
		if ( property_exists( $obj, $key ) && ! is_bool( $obj->$key ) ) {
			$this->add( $path . '/' . $key, 'type' );
		}
	}

	/** Whether a decoded JSON value is a finite number (and, if requested, an integer). */
	public static function is_number( mixed $value, bool $integer = false ): bool {
		if ( is_int( $value ) ) {
			return true;
		}
		if ( ! is_float( $value ) || ! is_finite( $value ) ) {
			return false;
		}
		return ! $integer || floor( $value ) === $value;
	}

	private function num( stdClass $obj, string $key, string $path, float $min, float $max, bool $integer = false ): void {
		if ( ! property_exists( $obj, $key ) ) {
			return;
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( ! self::is_number( $value, $integer ) ) {
			$this->add( $at, 'type' );
			return;
		}
		if ( $value < $min || $value > $max ) {
			$this->add( $at, 'range' );
		}
	}

	/**
	 * Checks an enumerated string value.
	 *
	 * @param stdClass     $obj     Parent object.
	 * @param string       $key     Property name.
	 * @param string       $path    JSON pointer of the parent.
	 * @param list<string> $allowed Allowed values.
	 */
	private function enumeration( stdClass $obj, string $key, string $path, array $allowed ): void {
		if ( ! property_exists( $obj, $key ) ) {
			return;
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( ! is_string( $value ) ) {
			$this->add( $at, 'type' );
			return;
		}
		if ( ! in_array( $value, $allowed, true ) ) {
			$this->add( $at, 'enum' );
		}
	}

	private function color( stdClass $obj, string $key, string $path, bool $nullable ): void {
		if ( ! property_exists( $obj, $key ) ) {
			return;
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( null === $value && $nullable ) {
			return;
		}
		if ( ! is_string( $value ) ) {
			$this->add( $at, 'type' );
			return;
		}
		if ( 1 !== preg_match( self::COLOR_PATTERN, $value ) ) {
			$this->add( $at, 'pattern' );
		}
	}

	private function attachment( stdClass $obj, string $key, string $path ): void {
		if ( ! property_exists( $obj, $key ) || null === $obj->$key ) {
			return;
		}
		$this->num( $obj, $key, $path, 1, 9007199254740991, true );
	}

	private function id( stdClass $obj, string $key, string $path, bool $unique ): void {
		if ( ! property_exists( $obj, $key ) ) {
			return;
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( ! is_string( $value ) ) {
			$this->add( $at, 'type' );
			return;
		}
		if ( 1 !== preg_match( self::ID_PATTERN, $value ) ) {
			$this->add( $at, 'pattern' );
			return;
		}
		if ( $unique ) {
			if ( isset( $this->ids[ $value ] ) ) {
				$this->add( $at, 'duplicate_id' );
			}
			$this->ids[ $value ] = true;
		}
	}

	/**
	 * Returns the list stored under `$key`, reporting type and count issues.
	 *
	 * @return array<int, mixed>
	 */
	private function list_of( stdClass $obj, string $key, string $path, int $min, int $max ): array {
		if ( ! property_exists( $obj, $key ) ) {
			return array();
		}
		$value = $obj->$key;
		$at    = $path . '/' . $key;
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$this->add( $at, 'type' );
			return array();
		}
		$count = count( $value );
		if ( $count < $min || $count > $max ) {
			$this->add( $at, 'count' );
		}
		return $value;
	}

	private function validate_settings( mixed $value, string $path ): void {
		$settings = $this->object( $value, $path, array( 'label', 'layout', 'maxWidth', 'autoplay', 'loop', 'showArrows', 'showDots' ) );
		if ( null === $settings ) {
			return;
		}
		$this->str( $settings, 'label', $path, 0, Limits::LABEL_LENGTH );
		$this->enumeration( $settings, 'layout', $path, array( 'boxed', 'full' ) );
		$this->num( $settings, 'maxWidth', $path, Limits::MAX_WIDTH_MIN, Limits::MAX_WIDTH_MAX, true );
		$this->bool( $settings, 'autoplay', $path );
		$this->bool( $settings, 'loop', $path );
		$this->bool( $settings, 'showArrows', $path );
		$this->bool( $settings, 'showDots', $path );
	}

	private function validate_breakpoints( mixed $value, string $path ): void {
		$breakpoints = $this->object( $value, $path, array( 'desktop', 'tablet', 'mobile' ) );
		if ( null === $breakpoints ) {
			return;
		}
		$min_widths = array();
		foreach ( array( 'desktop', 'tablet', 'mobile' ) as $name ) {
			if ( ! property_exists( $breakpoints, $name ) ) {
				continue;
			}
			$at         = $path . '/' . $name;
			$breakpoint = $this->object( $breakpoints->$name, $at, array( 'minWidth', 'stageWidth', 'stageHeight' ) );
			if ( null === $breakpoint ) {
				continue;
			}
			$this->num( $breakpoint, 'minWidth', $at, 0, Limits::BREAKPOINT_MAX, true );
			$this->num( $breakpoint, 'stageWidth', $at, Limits::STAGE_MIN, Limits::STAGE_MAX, true );
			$this->num( $breakpoint, 'stageHeight', $at, Limits::STAGE_HEIGHT_MIN, Limits::STAGE_HEIGHT_MAX, true );
			if ( property_exists( $breakpoint, 'minWidth' ) && self::is_number( $breakpoint->minWidth, true ) ) {
				$min_widths[ $name ] = (float) $breakpoint->minWidth;
			}
		}
		$mobile  = $min_widths['mobile'] ?? null;
		$tablet  = $min_widths['tablet'] ?? null;
		$desktop = $min_widths['desktop'] ?? null;
		if ( null !== $mobile && 0.0 !== $mobile ) {
			$this->add( $path . '/mobile/minWidth', 'breakpoint_order' );
		}
		if ( null !== $mobile && null !== $tablet && $tablet <= $mobile ) {
			$this->add( $path . '/tablet/minWidth', 'breakpoint_order' );
		}
		if ( null !== $tablet && null !== $desktop && $desktop <= $tablet ) {
			$this->add( $path . '/desktop/minWidth', 'breakpoint_order' );
		}
	}

	/**
	 * Validates the font reference table.
	 *
	 * @return array<string, true> Known font reference IDs.
	 */
	private function validate_font_refs( stdClass $doc ): array {
		$ref_ids = array();
		foreach ( $this->list_of( $doc, 'fontRefs', '', 0, Limits::FONT_REFS ) as $index => $entry ) {
			$at  = '/fontRefs/' . $index;
			$ref = $this->object( $entry, $at, array( 'id', 'installationId', 'weight', 'style' ) );
			if ( null === $ref ) {
				continue;
			}
			$this->id( $ref, 'id', $at, false );
			if ( property_exists( $ref, 'id' ) && is_string( $ref->id ) ) {
				if ( isset( $ref_ids[ $ref->id ] ) ) {
					$this->add( $at . '/id', 'duplicate_id' );
				}
				$ref_ids[ $ref->id ] = true;
			}
			$this->id( $ref, 'installationId', $at, false );
			$this->num( $ref, 'weight', $at, 100, 900, true );
			if ( property_exists( $ref, 'weight' ) && self::is_number( $ref->weight, true ) && $ref->weight >= 100 && $ref->weight <= 900 && 0.0 !== fmod( (float) $ref->weight, 100.0 ) ) {
				$this->add( $at . '/weight', 'range' );
			}
			$this->enumeration( $ref, 'style', $at, array( 'normal', 'italic' ) );
		}
		return $ref_ids;
	}

	private function validate_layout_value( stdClass $obj, string $key, string $path ): void {
		switch ( $key ) {
			case 'x':
			case 'y':
				$this->num( $obj, $key, $path, -Limits::COORDINATE, Limits::COORDINATE );
				return;
			case 'width':
			case 'height':
				$this->num( $obj, $key, $path, Limits::SIZE_MIN, Limits::SIZE_MAX );
				return;
			case 'anchorX':
				$this->enumeration( $obj, $key, $path, array( 'left', 'center', 'right' ) );
				return;
			case 'anchorY':
				$this->enumeration( $obj, $key, $path, array( 'top', 'center', 'bottom' ) );
				return;
			case 'rotation':
				$this->num( $obj, $key, $path, -Limits::ROTATION_MAX, Limits::ROTATION_MAX );
				return;
			case 'visible':
				$this->bool( $obj, $key, $path );
				return;
		}
	}

	private function validate_style_value( stdClass $obj, string $key, string $path ): void {
		switch ( $key ) {
			case 'fontRef':
				if ( property_exists( $obj, 'fontRef' ) && null !== $obj->fontRef ) {
					$this->id( $obj, 'fontRef', $path, false );
				}
				return;
			case 'fontSize':
				$this->num( $obj, $key, $path, Limits::FONT_SIZE_MIN, Limits::FONT_SIZE_MAX );
				return;
			case 'lineHeight':
				$this->num( $obj, $key, $path, Limits::LINE_HEIGHT_MIN, Limits::LINE_HEIGHT_MAX );
				return;
			case 'letterSpacing':
				$this->num( $obj, $key, $path, Limits::LETTER_SPACING_MIN, Limits::LETTER_SPACING_MAX );
				return;
			case 'color':
				$this->color( $obj, $key, $path, false );
				return;
			case 'textAlign':
				$this->enumeration( $obj, $key, $path, array( 'left', 'center', 'right' ) );
				return;
			case 'backgroundColor':
				$this->color( $obj, $key, $path, true );
				return;
			case 'borderRadius':
				$this->num( $obj, $key, $path, 0, Limits::RADIUS_MAX );
				return;
			case 'paddingX':
			case 'paddingY':
				$this->num( $obj, $key, $path, 0, Limits::PADDING_MAX );
				return;
			case 'opacity':
				$this->num( $obj, $key, $path, 0, 1 );
				return;
			case 'borderWidth':
				$this->num( $obj, $key, $path, 0, Limits::BORDER_WIDTH_MAX );
				return;
			case 'borderColor':
				$this->color( $obj, $key, $path, false );
				return;
			case 'shadowX':
			case 'shadowY':
				$this->num( $obj, $key, $path, -Limits::SHADOW_OFFSET_MAX, Limits::SHADOW_OFFSET_MAX );
				return;
			case 'shadowBlur':
				$this->num( $obj, $key, $path, 0, Limits::SHADOW_BLUR_MAX );
				return;
			case 'shadowColor':
				$this->color( $obj, $key, $path, true );
				return;
			case 'shadowOpacity':
				$this->num( $obj, $key, $path, 0, 1 );
				return;
		}
	}

	private function validate_phase( stdClass $obj, string $path, bool $text_enter = false ): void {
		$this->enumeration( $obj, 'preset', $path, $text_enter ? array_merge( self::ANIMATION_PRESETS, self::TEXT_ENTRANCES ) : self::ANIMATION_PRESETS );
		$this->num( $obj, 'startMs', $path, 0, Limits::ANIMATION_START_MAX_MS, true );
		$this->num( $obj, 'durationMs', $path, 0, Limits::ANIMATION_DURATION_MAX_MS, true );
		$this->enumeration( $obj, 'easing', $path, self::EASINGS );
		$this->num( $obj, 'distance', $path, 0, Limits::ANIMATION_DISTANCE_MAX );
	}

	private static function is_animation_number( mixed $value ): bool {
		return self::is_number( $value, true ) && $value >= 0;
	}

	private function validate_animation( mixed $value, string $path, bool $text ): void {
		$animation = $this->object( $value, $path, array( 'enter', 'exit' ) );
		if ( null === $animation ) {
			return;
		}
		$enter_end = null;
		if ( property_exists( $animation, 'enter' ) ) {
			$fly   = $text && 'chars-fly' === ( $animation->enter->preset ?? null );
			$enter = $this->object( $animation->enter, $path . '/enter', self::PHASE_KEYS, $fly ? array( 'flyFrom', 'bounce' ) : array() );
			if ( null !== $enter && $fly ) {
				$this->enumeration( $enter, 'flyFrom', $path . '/enter', array( 'left', 'right', 'top', 'bottom' ) );
				$this->bool( $enter, 'bounce', $path . '/enter' );
			}
			if ( null !== $enter ) {
				$this->validate_phase( $enter, $path . '/enter', $text );
				if ( property_exists( $enter, 'startMs' ) && property_exists( $enter, 'durationMs' )
					&& self::is_animation_number( $enter->startMs ) && self::is_animation_number( $enter->durationMs ) ) {
					$enter_end = $enter->startMs + $enter->durationMs;
				}
			}
		}
		if ( ! property_exists( $animation, 'exit' ) ) {
			return;
		}
		$at  = $path . '/exit';
		$raw = $animation->exit;
		if ( ! $raw instanceof stdClass ) {
			$this->add( $at, 'type' );
			return;
		}
		$mode = property_exists( $raw, 'mode' ) ? $raw->mode : null;
		if ( 'slide-end' === $mode ) {
			$this->object( $raw, $at, array( 'mode' ) );
			return;
		}
		if ( 'timed' !== $mode ) {
			$this->add( $at . '/mode', property_exists( $raw, 'mode' ) ? 'enum' : 'required' );
			return;
		}
		$exit = $this->object( $raw, $at, array_merge( array( 'mode' ), self::PHASE_KEYS ) );
		if ( null === $exit ) {
			return;
		}
		$this->validate_phase( $exit, $at );
		if ( null !== $enter_end && property_exists( $exit, 'startMs' ) && self::is_animation_number( $exit->startMs ) && $exit->startMs < $enter_end ) {
			$this->add( $at . '/startMs', 'animation_order' );
		}
	}

	private function validate_overrides( mixed $value, string $path ): void {
		$overrides = $this->object( $value, $path, array(), array( 'tablet', 'mobile' ) );
		if ( null === $overrides ) {
			return;
		}
		foreach ( array( 'tablet', 'mobile' ) as $name ) {
			if ( ! property_exists( $overrides, $name ) ) {
				continue;
			}
			$at       = $path . '/' . $name;
			$override = $this->object( $overrides->$name, $at, array(), array( 'layout', 'style' ) );
			if ( null === $override ) {
				continue;
			}
			if ( property_exists( $override, 'layout' ) ) {
				$layout = $this->object( $override->layout, $at . '/layout', array(), self::LAYOUT_KEYS );
				if ( null !== $layout ) {
					foreach ( self::LAYOUT_KEYS as $key ) {
						$this->validate_layout_value( $layout, $key, $at . '/layout' );
					}
				}
			}
			if ( property_exists( $override, 'style' ) ) {
				$style = $this->object( $override->style, $at . '/style', array(), self::OVERRIDABLE_STYLE_KEYS );
				if ( null !== $style ) {
					foreach ( self::OVERRIDABLE_STYLE_KEYS as $key ) {
						$this->validate_style_value( $style, $key, $at . '/style' );
					}
				}
			}
		}
	}

	/** Rich text: paragraphs of runs; at least one paragraph, bounded counts and total characters. */
	private function validate_rich( mixed $value, string $path ): void {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$this->add( $path, 'type' );
			return;
		}
		if ( count( $value ) < 1 || count( $value ) > Limits::RICH_PARAGRAPHS ) {
			$this->add( $path, 'count' );
		}
		$characters = 0;
		foreach ( $value as $index => $paragraph ) {
			$at    = $path . '/' . $index;
			$entry = $this->object( $paragraph, $at, array( 'runs' ) );
			if ( null === $entry ) {
				continue;
			}
			foreach ( $this->list_of( $entry, 'runs', $at, 0, Limits::RICH_RUNS_PER_PARAGRAPH ) as $run_index => $run ) {
				$run_at = $at . '/runs/' . $run_index;
				$item   = $this->object( $run, $run_at, array( 'text' ), array( 'bold', 'italic', 'link' ) );
				if ( null === $item ) {
					continue;
				}
				$this->str( $item, 'text', $run_at, 1, Limits::TEXT_LENGTH );
				if ( is_string( $item->text ?? null ) ) {
					$characters += mb_strlen( $item->text, 'UTF-8' );
				}
				$this->bool( $item, 'bold', $run_at );
				$this->bool( $item, 'italic', $run_at );
				if ( ! property_exists( $item, 'link' ) ) {
					continue;
				}
				$link_at = $run_at . '/link';
				$link    = $this->object( $item->link, $link_at, array( 'url' ), array( 'newTab' ) );
				if ( null === $link ) {
					continue;
				}
				$this->str( $link, 'url', $link_at, 1, Limits::URL_LENGTH );
				if ( is_string( $link->url ?? null ) && '' !== $link->url && 1 !== preg_match( self::LINK_PATTERN, $link->url ) ) {
					$this->add( $link_at . '/url', 'url' );
				}
				$this->bool( $link, 'newTab', $link_at );
			}
		}
		if ( $characters > Limits::TEXT_LENGTH ) {
			$this->add( $path, 'length' );
		}
	}

	private function validate_content( mixed $type, mixed $value, string $path ): void {
		switch ( $type ) {
			case 'text':
				$content = $this->object( $value, $path, array( 'text', 'tag' ), array( 'rich' ) );
				if ( null === $content ) {
					return;
				}
				$this->str( $content, 'text', $path, 0, Limits::TEXT_LENGTH );
				$this->enumeration( $content, 'tag', $path, self::TEXT_TAGS );
				if ( property_exists( $content, 'rich' ) ) {
					$this->validate_rich( $content->rich, $path . '/rich' );
				}
				return;
			case 'image':
				$content = $this->object( $value, $path, array( 'attachmentId', 'alt', 'decorative', 'fit' ), array( 'linkUrl', 'linkNewTab', 'focalX', 'focalY' ) );
				if ( null === $content ) {
					return;
				}
				$this->num( $content, 'focalX', $path, 0, 100 );
				$this->num( $content, 'focalY', $path, 0, 100 );
				$this->str( $content, 'linkUrl', $path, 0, Limits::URL_LENGTH );
				if ( property_exists( $content, 'linkUrl' ) && is_string( $content->linkUrl ) && '' !== $content->linkUrl && 1 !== preg_match( self::LINK_PATTERN, $content->linkUrl ) ) {
					$this->add( $path . '/linkUrl', 'url' );
				}
				$this->bool( $content, 'linkNewTab', $path );
				$this->attachment( $content, 'attachmentId', $path );
				$this->str( $content, 'alt', $path, 0, Limits::ALT_LENGTH );
				$this->bool( $content, 'decorative', $path );
				$this->enumeration( $content, 'fit', $path, array( 'cover', 'contain' ) );
				return;
			case 'button':
				$content = $this->object( $value, $path, array( 'label', 'url', 'newTab' ), self::BUTTON_STATE_KEYS );
				if ( null === $content ) {
					return;
				}
				foreach ( self::BUTTON_STATE_KEYS as $state_key ) {
					$this->color( $content, $state_key, $path, false );
				}
				$this->str( $content, 'label', $path, 1, Limits::BUTTON_LABEL_LENGTH );
				$this->str( $content, 'url', $path, 1, Limits::URL_LENGTH );
				if ( property_exists( $content, 'url' ) && is_string( $content->url ) && '' !== $content->url && 1 !== preg_match( self::LINK_PATTERN, $content->url ) ) {
					$this->add( $path . '/url', 'url' );
				}
				$this->bool( $content, 'newTab', $path );
				return;
			case 'shape':
				$content = $this->object( $value, $path, array( 'kind' ) );
				if ( null === $content ) {
					return;
				}
				$this->enumeration( $content, 'kind', $path, self::SHAPE_KINDS );
				return;
			case 'effect':
				$content = $this->object( $value, $path, array( 'effect', 'schemaVersion', 'seed', 'quality', 'params' ), array( 'preset', 'alt', 'fallbackImageId', 'assets' ) );
				if ( null !== $content ) {
					$this->validate_effect( $content, $path );
				}
				return;
			default:
				// The layer type itself is reported by validate_layer(); content cannot be checked.
				return;
		}
	}

	/**
	 * Effect layer content: bounded envelope, then the parameters against the type's schema.
	 *
	 * Unknown types (an add-on was deactivated) stay valid and keep their bounded parameters; they
	 * render the static fallback. Parameters of another `schemaVersion` than the installed module's
	 * are only bounded here (older: the module upgrades them at runtime; newer: static fallback).
	 */
	private function validate_effect( stdClass $content, string $path ): void {
		$type = $content->effect ?? null;
		if ( property_exists( $content, 'effect' ) ) {
			if ( ! is_string( $type ) ) {
				$this->add( $path . '/effect', 'type' );
			} elseif ( strlen( $type ) > 64 || 1 !== preg_match( self::EFFECT_TYPE_PATTERN, $type ) ) {
				$this->add( $path . '/effect', 'pattern' );
			}
		}
		$this->num( $content, 'schemaVersion', $path, 1, 1000, true );
		$this->num( $content, 'seed', $path, 0, 2147483647, true );
		$this->enumeration( $content, 'quality', $path, self::EFFECT_QUALITY );
		$this->str( $content, 'preset', $path, 0, Limits::ID_LENGTH );
		$this->str( $content, 'alt', $path, 0, Limits::ALT_LENGTH );
		$this->attachment( $content, 'fallbackImageId', $path );
		if ( property_exists( $content, 'assets' ) ) {
			$this->validate_effect_assets( $content->assets, $path . '/assets' );
		}
		if ( ! property_exists( $content, 'params' ) ) {
			return;
		}
		$at     = $path . '/params';
		$params = $content->params;
		if ( ! $params instanceof stdClass ) {
			$this->add( $at, 'type' );
			return;
		}
		if ( strlen( CanonicalJson::encode( $params ) ) > Limits::EFFECT_PARAMS_BYTES || self::depth( $params ) > Limits::EFFECT_PARAMS_DEPTH ) {
			$this->add( $at, 'length' );
			return;
		}
		$descriptor = is_string( $type ) && null !== $this->effects ? $this->effects->find( $type ) : null;
		$version    = $content->schemaVersion ?? null;
		if ( null === $descriptor || ! self::is_number( $version, true ) ) {
			return;
		}
		// Only parameters of exactly the installed schema version are checked. Older ones are upgraded by
		// the module at runtime; newer ones (an add-on was downgraded) cannot be judged and render the
		// static fallback instead of breaking the published page.
		if ( (int) $version === $descriptor->schema_version ) {
			foreach ( EffectSchema::validate( $descriptor->schema, $params ) as $issue ) {
				$this->add( $at . $issue->path, $issue->code );
			}
		}
	}

	private function validate_effect_assets( mixed $value, string $path ): void {
		if ( ! $value instanceof stdClass ) {
			$this->add( $path, 'type' );
			return;
		}
		$entries = get_object_vars( $value );
		if ( count( $entries ) > Limits::EFFECT_ASSETS ) {
			$this->add( $path, 'count' );
		}
		foreach ( $entries as $key => $attachment ) {
			$at = $path . '/' . EffectSchema::escape( (string) $key );
			if ( 1 !== preg_match( self::ID_PATTERN, (string) $key ) ) {
				$this->add( $at, 'pattern' );
			} elseif ( ! self::is_number( $attachment, true ) ) {
				$this->add( $at, 'type' );
			} elseif ( $attachment < 1 || $attachment > 9007199254740991 ) {
				$this->add( $at, 'range' );
			}
		}
	}

	/** Nesting depth of a decoded JSON value (a scalar is 0, an empty container 1). */
	private static function depth( mixed $value ): int {
		if ( $value instanceof stdClass ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return 0;
		}
		$deepest = 0;
		foreach ( $value as $child ) {
			$deepest = max( $deepest, self::depth( $child ) );
		}
		return 1 + $deepest;
	}

	/**
	 * Validates one layer.
	 *
	 * @param mixed               $value     Decoded layer.
	 * @param string              $path      JSON pointer.
	 * @param array<string, true> $font_refs Known font reference IDs.
	 */
	private function validate_layer( mixed $value, string $path, array $font_refs ): void {
		$layer = $this->object( $value, $path, array( 'id', 'type', 'name', 'locked', 'content', 'layout', 'style', 'overrides', 'animation' ) );
		if ( null === $layer ) {
			return;
		}
		$this->id( $layer, 'id', $path, true );
		$this->enumeration( $layer, 'type', $path, self::LAYER_TYPES );
		$this->str( $layer, 'name', $path, 0, Limits::NAME_LENGTH );
		$this->bool( $layer, 'locked', $path );
		if ( property_exists( $layer, 'content' ) ) {
			$this->validate_content( property_exists( $layer, 'type' ) ? $layer->type : null, $layer->content, $path . '/content' );
		}
		if ( property_exists( $layer, 'layout' ) ) {
			$layout = $this->object( $layer->layout, $path . '/layout', self::LAYOUT_KEYS );
			if ( null !== $layout ) {
				foreach ( self::LAYOUT_KEYS as $key ) {
					$this->validate_layout_value( $layout, $key, $path . '/layout' );
				}
			}
		}
		if ( property_exists( $layer, 'style' ) ) {
			$style = $this->object( $layer->style, $path . '/style', self::STYLE_KEYS, self::OPTIONAL_STYLE_KEYS );
			if ( null !== $style ) {
				foreach ( array_merge( self::STYLE_KEYS, self::OPTIONAL_STYLE_KEYS ) as $key ) {
					$this->validate_style_value( $style, $key, $path . '/style' );
				}
				if ( property_exists( $style, 'fontRef' ) && is_string( $style->fontRef ) && 1 === preg_match( self::ID_PATTERN, $style->fontRef ) && ! isset( $font_refs[ $style->fontRef ] ) ) {
					$this->add( $path . '/style/fontRef', 'reference' );
				}
			}
		}
		if ( property_exists( $layer, 'overrides' ) ) {
			$this->validate_overrides( $layer->overrides, $path . '/overrides' );
		}
		if ( property_exists( $layer, 'animation' ) ) {
			$this->validate_animation( $layer->animation, $path . '/animation', isset( $layer->type ) && 'text' === $layer->type );
		}
	}

	/**
	 * Validates one slide.
	 *
	 * @param mixed               $value     Decoded slide.
	 * @param string              $path      JSON pointer.
	 * @param array<string, true> $font_refs Known font reference IDs.
	 */
	private function validate_slide( mixed $value, string $path, array $font_refs ): void {
		$slide = $this->object( $value, $path, array( 'id', 'name', 'enabled', 'durationMs', 'background', 'transition', 'layers' ), array( 'effects' ) );
		if ( null === $slide ) {
			return;
		}
		if ( property_exists( $slide, 'effects' ) ) {
			$at      = $path . '/effects';
			$effects = $this->object( $slide->effects, $at, array(), array( 'cinematic', 'lightSweep' ) );
			if ( null !== $effects ) {
				$this->bool( $effects, 'cinematic', $at );
				$this->bool( $effects, 'lightSweep', $at );
			}
		}
		$this->id( $slide, 'id', $path, true );
		$this->str( $slide, 'name', $path, 0, Limits::NAME_LENGTH );
		$this->bool( $slide, 'enabled', $path );
		$this->num( $slide, 'durationMs', $path, Limits::SLIDE_DURATION_MIN_MS, Limits::SLIDE_DURATION_MAX_MS, true );
		if ( property_exists( $slide, 'background' ) ) {
			$at         = $path . '/background';
			$background = $this->object( $slide->background, $at, array( 'color', 'attachmentId', 'fit' ), array( 'overlayColor', 'overlayOpacity', 'focalX', 'focalY' ) );
			if ( null !== $background ) {
				$this->color( $background, 'overlayColor', $at, true );
				$this->num( $background, 'overlayOpacity', $at, 0, 1 );
				$this->num( $background, 'focalX', $at, 0, 100 );
				$this->num( $background, 'focalY', $at, 0, 100 );
				$this->color( $background, 'color', $at, true );
				$this->attachment( $background, 'attachmentId', $at );
				$this->enumeration( $background, 'fit', $at, array( 'cover', 'contain' ) );
			}
		}
		if ( property_exists( $slide, 'transition' ) ) {
			$at         = $path . '/transition';
			$transition = $this->object( $slide->transition, $at, array( 'type', 'durationMs' ) );
			if ( null !== $transition ) {
				$this->enumeration( $transition, 'type', $at, array( 'cut', 'fade', 'slide' ) );
				$this->num( $transition, 'durationMs', $at, 0, Limits::TRANSITION_MAX_MS, true );
			}
		}
		$effect_layers = 0;
		foreach ( $this->list_of( $slide, 'layers', $path, 0, Limits::LAYERS_PER_SLIDE ) as $index => $layer ) {
			if ( $layer instanceof stdClass && 'effect' === ( $layer->type ?? null ) && Limits::EFFECT_LAYERS_PER_SLIDE + 1 === ++$effect_layers ) {
				$this->add( $path . '/layers', 'count' );
			}
			$this->validate_layer( $layer, $path . '/layers/' . $index, $font_refs );
		}
	}
}
