import { LIMITS } from '@shared/limits';
import type { AnimationPhase, LayerAnimation } from '@shared/types';

export type ClipKind = 'enter' | 'exit';
export type ClipField = 'startMs' | 'durationMs';

export function clipPhase(animation: LayerAnimation, kind: ClipKind): AnimationPhase | null {
  if (kind === 'enter') return animation.enter;
  return animation.exit.mode === 'timed' ? animation.exit : null;
}

/** UI bounds for the existing v1 timing fields. Moving a clip preserves its length. */
export function clipBounds(animation: LayerAnimation, kind: ClipKind, field: ClipField) {
  const phase = clipPhase(animation, kind);
  if (!phase) return null;
  const enterEnd = animation.enter.startMs + animation.enter.durationMs;
  const exitStart =
    kind === 'enter' && animation.exit.mode === 'timed' ? animation.exit.startMs : Infinity;
  const min = kind === 'exit' && field === 'startMs' ? enterEnd : 0;
  const max =
    field === 'startMs'
      ? Math.min(LIMITS.animationStartMaxMs, exitStart - phase.durationMs)
      : Math.min(LIMITS.animationDurationMaxMs, exitStart - phase.startMs);
  return max >= min ? { min, max } : null;
}

export function clipEdit(
  animation: LayerAnimation,
  kind: ClipKind,
  field: ClipField,
  value: number,
): AnimationPhase | null {
  const phase = clipPhase(animation, kind);
  const bounds = clipBounds(animation, kind, field);
  if (!phase || !bounds || !Number.isFinite(value)) return null;
  return { ...phase, [field]: Math.min(bounds.max, Math.max(bounds.min, Math.round(value))) };
}
