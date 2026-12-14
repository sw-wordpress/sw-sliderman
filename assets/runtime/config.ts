import { ANIMATION_PRESETS, ENTER_PRESETS, EASINGS, FLY_DIRECTIONS } from '@shared/types';
import type {
  AnimationPhase,
  Breakpoints,
  ExitAnimation,
  LayerAnimation,
  TransitionType,
  SlideEffects,
} from '@shared/types';
import type { TimedSlide } from '@shared/schedule';
import type { EffectEntry } from '../browser/gpuHost';

/**
 * Public runtime configuration printed by src/Rendering/SliderRenderer.php::config_json().
 * Parsed defensively: the markup may come from a cache or a different plugin version.
 */
export interface RuntimeSlide extends TimedSlide {
  readonly id: string;
  readonly effects?: SlideEffects;
  readonly transition: { readonly type: TransitionType; readonly durationMs: number };
}

export interface RuntimeConfig {
  readonly autoplay: boolean;
  readonly loop: boolean;
  readonly breakpoints: Breakpoints;
  readonly slides: readonly RuntimeSlide[];
  /** GPU effect layers the server found startable (empty on pages without effects). */
  readonly effects: readonly EffectEntry[];
}

type Json = Record<string, unknown>;

function isObject(value: unknown): value is Json {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function num(value: unknown, fallback: number): number {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : fallback;
}

function oneOf<T extends string>(value: unknown, allowed: readonly T[], fallback: T): T {
  return typeof value === 'string' && (allowed as readonly string[]).includes(value)
    ? (value as T)
    : fallback;
}

function phase(value: unknown, enter = false): AnimationPhase {
  const raw = isObject(value) ? value : {};
  return {
    ...(enter && raw.preset === 'chars-fly'
      ? { flyFrom: oneOf(raw.flyFrom, FLY_DIRECTIONS, 'left'), bounce: raw.bounce === true }
      : {}),
    preset: oneOf(raw.preset, enter ? ENTER_PRESETS : ANIMATION_PRESETS, 'none'),
    startMs: num(raw.startMs, 0),
    durationMs: num(raw.durationMs, 0),
    easing: oneOf(raw.easing, EASINGS, 'ease'),
    distance: num(raw.distance, 0),
  };
}

function animation(value: unknown): LayerAnimation {
  const raw = isObject(value) ? value : {};
  const exitRaw = isObject(raw.exit) ? raw.exit : {};
  const exit: ExitAnimation =
    exitRaw.mode === 'timed' ? { mode: 'timed', ...phase(exitRaw) } : { mode: 'slide-end' };
  return { enter: phase(raw.enter, true), exit };
}

function breakpoints(value: unknown): Breakpoints | null {
  if (!isObject(value)) return null;
  const read = (
    name: string,
  ): { minWidth: number; stageWidth: number; stageHeight: number } | null => {
    const bp = value[name];
    if (!isObject(bp)) return null;
    const stageWidth = num(bp.stageWidth, 0);
    const stageHeight = num(bp.stageHeight, 0);
    if (stageWidth <= 0 || stageHeight <= 0) return null;
    return { minWidth: num(bp.minWidth, 0), stageWidth, stageHeight };
  };
  const desktop = read('desktop');
  const tablet = read('tablet');
  const mobile = read('mobile');
  return desktop && tablet && mobile ? { desktop, tablet, mobile } : null;
}

const QUALITIES = ['auto', 'low', 'medium', 'high', 'ultra'] as const;

function effectEntries(value: unknown): EffectEntry[] {
  if (!Array.isArray(value)) return [];
  const entries: EffectEntry[] = [];
  for (const raw of value.slice(0, 150)) {
    if (!isObject(raw)) continue;
    const { layerId, type, module } = raw;
    if (typeof layerId !== 'string' || typeof type !== 'string' || typeof module !== 'string')
      continue;
    const assets: Record<string, { url: string; width: number; height: number }> = {};
    for (const [key, asset] of Object.entries(isObject(raw.assets) ? raw.assets : {})) {
      if (isObject(asset) && typeof asset.url === 'string') {
        assets[key] = { url: asset.url, width: num(asset.width, 0), height: num(asset.height, 0) };
      }
    }
    entries.push({
      layerId,
      type,
      schemaVersion: Math.max(1, num(raw.schemaVersion, 1)),
      seed: num(raw.seed, 0),
      quality: oneOf(raw.quality, QUALITIES, 'auto'),
      continuous: raw.continuous !== false,
      module,
      params: isObject(raw.params) ? raw.params : {},
      assets,
    });
  }
  return entries;
}

export function parseConfig(text: string): RuntimeConfig | null {
  let raw: unknown;
  try {
    raw = JSON.parse(text);
  } catch {
    return null;
  }
  if (!isObject(raw) || !Array.isArray(raw.slides)) return null;
  const bps = breakpoints(raw.breakpoints);
  if (!bps) return null;
  const slides: RuntimeSlide[] = raw.slides.filter(isObject).map((slide) => {
    const transition = isObject(slide.transition) ? slide.transition : {};
    const effects = isObject(slide.effects) ? slide.effects : {};
    return {
      id: typeof slide.id === 'string' ? slide.id : '',
      durationMs: Math.max(1000, num(slide.durationMs, 6000)),
      effects: { cinematic: effects.cinematic === true, lightSweep: effects.lightSweep === true },
      transition: {
        type: oneOf(transition.type, ['cut', 'fade', 'slide'] as const, 'fade'),
        durationMs: num(transition.durationMs, 0),
      },
      layers: Array.isArray(slide.layers)
        ? slide.layers.filter(isObject).map((layer) => ({
            id: typeof layer.id === 'string' ? layer.id : '',
            animation: animation(layer.animation),
          }))
        : [],
    };
  });
  return {
    autoplay: raw.autoplay === true,
    loop: raw.loop !== false,
    breakpoints: bps,
    slides,
    effects: effectEntries(raw.effects),
  };
}
