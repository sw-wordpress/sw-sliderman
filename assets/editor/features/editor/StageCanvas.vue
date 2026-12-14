<script setup lang="ts">
import type { HeroPlayback } from '../../../browser/heroEffects';
import { prepareImages } from '../../../browser/images';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { playEntrance } from '../../../browser/textEntrance';
import { exitKeyframes, phaseTiming } from '@shared/animation';
import { focalPosition, layerDeclarations, slideBackgroundCss, styleObject } from '@shared/css';
import { overflowsStage, resolveLayer, resolveLayerLayout, type StageBox } from '@shared/layout';
import { scheduleSlide, type SlideSchedule } from '@shared/schedule';
import type { Layer, SliderDocument } from '@shared/types';
import { useEditorStore } from '@editor/stores/editor';
import { __, sprintf } from '@editor/i18n';
import { formatNumber } from '@editor/utils/format';
import { nextMeasurement } from '@editor/utils/measure';
import LayerContent from './LayerContent.vue';
import { useInstalledFonts } from '@editor/composables/useInstalledFonts';

/**
 * The canvas renders the same markup classes and the same CSS declarations (shared/css.ts) as the
 * published slider, inside a `.sws-slider` container of `stageWidth * scale` pixels. Pointer
 * movements are converted back into logical stage pixels; zoom never changes document values.
 */
const editor = useEditorStore();
const props = withDefaults(defineProps<{ timelineTimeMs?: number | null }>(), { timelineTimeMs: null });
const scrubbing = computed(() => props.timelineTimeMs !== null);
const scroller = ref<HTMLElement | null>(null);
const stageEl = ref<HTMLElement | null>(null);
const { readyFor } = useInstalledFonts();
const fontsReady = ref(true);
const fontFallback = ref(false);
let fontWait = new AbortController();
watch(
  () =>
    editor.document?.fontRefs
      .map((ref) => `${ref.installationId}|${ref.weight}|${ref.style}`)
      .join(','),
  async () => {
    fontWait.abort();
    fontWait = new AbortController();
    const signal = fontWait.signal;
    fontsReady.value = false;
    const ok = await readyFor(editor.document?.fontRefs ?? [], signal);
    if (!signal.aborted) {
      fontFallback.value = !ok;
      fontsReady.value = true;
    }
  },
  { immediate: true },
);
const available = ref(800);
const availableHeight = ref(500);
const snapToGrid = ref(false);
const GRID = 10;
const SNAP_PX = 6;

let observer: ResizeObserver | null = null;
onMounted(() => {
  if (!scroller.value) return;
  observer = new ResizeObserver((entries) => {
    const width = entries[0]?.contentRect.width;
    const height = entries[0]?.contentRect.height;
    // Ignore sub-pixel jitter to avoid resize/scale feedback loops.
    availableHeight.value = nextMeasurement(availableHeight.value, height);
    available.value = nextMeasurement(available.value, width);
  });
  observer.observe(scroller.value);
});
onBeforeUnmount(() => {
  fontWait.abort();
  observer?.disconnect();
  cancelPreview();
  cancelPointer();
});

const stage = computed(() => editor.stage ?? { stageWidth: 1440, stageHeight: 600, minWidth: 0 });
const scale = computed(() => {
  const zoom = editor.zoom;
  if (zoom === 'fit')
    return Math.min(
      1,
      Math.max(0.1, available.value / stage.value.stageWidth),
      Math.max(0.1, availableHeight.value / stage.value.stageHeight),
    );
  return zoom;
});
const frameWidth = computed(() => Math.round(stage.value.stageWidth * scale.value));

const previewLayers = shallowRef(new Map<string, Layer>());
function renderLayer(layer: Layer, doc: SliderDocument) {
  const item = resolveLayer(layer, editor.device, doc.breakpoints);
  const css = layerDeclarations(
    item,
    stage.value.stageWidth,
    stage.value.stageHeight,
    doc.fontRefs,
    layer.type === 'shape' ? layer.content.kind : undefined,
  );
  return {
    layer,
    item,
    box: styleObject(css.box),
    body: styleObject(css.body),
    overflow: overflowsStage(item.box, stage.value.stageWidth, stage.value.stageHeight),
  };
}

// Keep unchanged layer styles stable between pointer frames.
const baseLayers = computed(() => {
  const doc = editor.document;
  return doc && editor.slide ? editor.slide.layers.map((layer) => renderLayer(layer, doc)) : [];
});
const resolved = computed(() => {
  const doc = editor.document;
  const changes = previewLayers.value;
  if (!doc || !changes.size) return baseLayers.value;
  return baseLayers.value.map((entry) => {
    const layer = changes.get(entry.layer.id);
    return layer ? renderLayer(layer, doc) : entry;
  });
});

const background = computed(() => {
  const slide = editor.slide;
  if (!slide) return null;
  const id = slide.background.attachmentId;
  return {
    color: slide.background.color ?? 'transparent',
    image: id !== null ? (editor.media[id]?.url ?? null) : null,
    fit: slide.background.fit,
    position: focalPosition(slide.background.focalX, slide.background.focalY) ?? undefined,
    // Same rules as the published stylesheet (overlay between image and stage).
    css: slideBackgroundCss(`.sws-canvas__frame .sws-sl-${slide.id}`, slide.background),
  };
});

// ---------- pointer interaction ----------
type Handle = 'n' | 's' | 'e' | 'w' | 'ne' | 'nw' | 'se' | 'sw';
interface PointerState {
  id: number;
  mode: 'move' | 'rotate' | Handle;
  startX: number;
  startY: number;
  boxes: Map<string, StageBox>;
  moved: boolean;
  /** Rotation only: screen centre of the layer, pointer angle and layer rotation at the start. */
  rotation?: { centerX: number; centerY: number; startAngle: number; startValue: number };
}
let pointer: PointerState | null = null;
const guides = ref<{ x: number | null; y: number | null }>({ x: null, y: null });

function startPointer(event: PointerEvent, layer: Layer, mode: PointerState['mode']): void {
  if (pointer || event.button !== 0 || !fontsReady.value || scrubbing.value) return;
  event.stopPropagation();
  if (mode === 'move' && !editor.selectedLayerIds.includes(layer.id)) {
    editor.selectLayer(layer.id, event.shiftKey);
  } else if (mode === 'move' && event.shiftKey) {
    editor.selectLayer(layer.id, true);
    return;
  }
  const targets = mode === 'move' ? editor.selectedLayers : [layer];
  const movable = targets.filter((l) => !l.locked);
  if (movable.length === 0) return;
  const boxes = new Map<string, StageBox>();
  for (const target of movable) {
    const entry = resolved.value.find((r) => r.layer.id === target.id);
    if (entry) boxes.set(target.id, entry.item.box);
  }
  (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
  pointer = {
    id: event.pointerId,
    mode,
    startX: event.clientX,
    startY: event.clientY,
    boxes,
    moved: false,
  };
  window.addEventListener('keydown', onEscape, true);
}

const ROTATE_SNAP_DEG = 15;
/** Angle of the pointer around the layer centre in degrees, 0 = straight above the centre. */
function pointerAngle(x: number, y: number, centerX: number, centerY: number): number {
  return (Math.atan2(y - centerY, x - centerX) * 180) / Math.PI + 90;
}

function startRotate(event: PointerEvent, layer: Layer): void {
  if (pointer || event.button !== 0 || !fontsReady.value || layer.locked) return;
  event.stopPropagation();
  const handle = event.currentTarget as HTMLElement;
  // The selection frame is not rotated, so its centre is the rotation centre of the layer.
  const frame = handle.parentElement?.getBoundingClientRect();
  if (!frame) return;
  const centerX = frame.left + frame.width / 2;
  const centerY = frame.top + frame.height / 2;
  handle.setPointerCapture(event.pointerId);
  pointer = {
    id: event.pointerId,
    mode: 'rotate',
    startX: event.clientX,
    startY: event.clientY,
    boxes: new Map(),
    moved: false,
    rotation: {
      centerX,
      centerY,
      startAngle: pointerAngle(event.clientX, event.clientY, centerX, centerY),
      // Read from the store, not from the (possibly not yet re-rendered) template prop.
      startValue: resolveLayerLayout(
        editor.slide?.layers.find((item) => item.id === layer.id) ?? layer,
        editor.device,
      ).rotation,
    },
  };
  pointerLayerId = layer.id;
  window.addEventListener('keydown', onEscape, true);
}
let pointerLayerId = '';

function snap(value: number, size: number, axis: 'x' | 'y'): number {
  const total = axis === 'x' ? stage.value.stageWidth : stage.value.stageHeight;
  const threshold = SNAP_PX / scale.value;
  // [snapped start position, guide line position]: start edge, centre, end edge of the stage.
  const candidates: Array<[number, number]> = [
    [0, 0],
    [total / 2 - size / 2, total / 2],
    [total - size, total],
  ];
  for (const [position, guide] of candidates) {
    if (Math.abs(value - position) <= threshold) {
      guides.value = { ...guides.value, [axis]: guide };
      return position;
    }
  }
  guides.value = { ...guides.value, [axis]: null };
  return snapToGrid.value ? Math.round(value / GRID) * GRID : value;
}

let pendingMove: PointerEvent | null = null;
let frame: number | null = null;

function onPointerMove(event: PointerEvent): void {
  if (!pointer || event.pointerId !== pointer.id) return;
  pendingMove = event;
  frame ??= requestAnimationFrame(renderMove);
}

function renderMove(): void {
  frame = null;
  const event = pendingMove;
  pendingMove = null;
  if (!event) return;
  if (!pointer || event.pointerId !== pointer.id) return;
  if (pointer.mode === 'rotate' && pointer.rotation) {
    const { centerX, centerY, startAngle, startValue } = pointer.rotation;
    const turned = pointerAngle(event.clientX, event.clientY, centerX, centerY) - startAngle;
    let value = startValue + turned;
    if (event.shiftKey) value = Math.round(value / ROTATE_SNAP_DEG) * ROTATE_SNAP_DEG;
    pointer.moved = true;
    previewLayers.value = editor.previewTransforms(new Map([[pointerLayerId, value]]), false);
    return;
  }
  const dx = (event.clientX - pointer.startX) / scale.value;
  const dy = (event.clientY - pointer.startY) / scale.value;
  if (!pointer.moved && Math.hypot(dx, dy) * scale.value < 2) return;
  pointer.moved = true;
  const changes = new Map<string, StageBox>();
  for (const [id, start] of pointer.boxes) {
    let { left, top, width, height } = start;
    if (pointer.mode === 'move') {
      left = pointer.boxes.size === 1 ? snap(start.left + dx, width, 'x') : start.left + dx;
      top = pointer.boxes.size === 1 ? snap(start.top + dy, height, 'y') : start.top + dy;
    } else {
      const mode = pointer.mode;
      if (mode.includes('e')) width = Math.max(8, start.width + dx);
      if (mode.includes('s')) height = Math.max(8, start.height + dy);
      if (mode.includes('w')) {
        width = Math.max(8, start.width - dx);
        left = start.left + start.width - width;
      }
      if (mode.includes('n')) {
        height = Math.max(8, start.height - dy);
        top = start.top + start.height - height;
      }
      if (event.shiftKey && start.height > 0) {
        // Keep the aspect ratio (useful for images).
        const ratio = start.width / start.height;
        if (mode === 'n' || mode === 's') width = height * ratio;
        else height = width / ratio;
      }
    }
    changes.set(id, { left, top, width, height });
  }
  previewLayers.value = editor.previewTransforms(changes, pointer.mode !== 'move');
}

function onPointerUp(event: PointerEvent): void {
  if (!pointer || event.pointerId !== pointer.id) return;
  // A fast release can arrive before the scheduled frame. Preserve the last move's modifiers.
  if (pendingMove) {
    if (frame !== null) cancelAnimationFrame(frame);
    renderMove();
  }
  const changes = previewLayers.value;
  cancelPointer();
  editor.commitTransforms(changes);
}

function cancelPointer(event?: PointerEvent): void {
  if (!pointer || (event && event.pointerId !== pointer.id)) return;
  if (frame !== null) cancelAnimationFrame(frame);
  frame = null;
  pendingMove = null;
  pointer = null;
  previewLayers.value = new Map();
  guides.value = { x: null, y: null };
  window.removeEventListener('keydown', onEscape, true);
}

// Never apply a stale preview after undo, a keyboard edit or a device change.
watch([() => editor.document, () => editor.slide, () => editor.device, scrubbing], () => cancelPointer(), { flush: 'sync' });

function onEscape(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    // Capture phase + stopImmediatePropagation: Escape only cancels the drag here and does not
    // also clear the selection through the editor's global shortcut handler.
    event.stopImmediatePropagation();
    cancelPointer();
  }
}

const selectionBoxes = computed(() =>
  resolved.value
    .filter((r) => editor.selectedLayerIds.includes(r.layer.id))
    .map((r) => ({ id: r.layer.id, layer: r.layer, box: r.box })),
);
const handles: Handle[] = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];

// ---------- animation preview ----------
const running: Animation[] = [];
let previewResources = new AbortController();
let hero: HeroPlayback | null = null;
let removeMotionListener: (() => void) | undefined;
onMounted(() => {
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const changed = (): void => {
    if (motion.matches) cancelPreview();
  };
  const hidden = (): void => {
    if (document.hidden) cancelPreview();
  };
  motion.addEventListener('change', changed);
  document.addEventListener('visibilitychange', hidden);
  removeMotionListener = () => {
    motion.removeEventListener('change', changed);
    document.removeEventListener('visibilitychange', hidden);
  };
});
onBeforeUnmount(() => removeMotionListener?.());
let previewTimer: number | null = null;
function animateLayers(element: HTMLElement, schedule: SlideSchedule, stageScale: number, scrub?: AbortSignal): Animation[] {
  const animations: Animation[] = [];
  for (const layer of schedule.layers) {
    const el = element.querySelector<HTMLElement>(
      `[data-sws-layer="${CSS.escape(layer.layerId)}"] .sws-layer__anim`,
    );
    if (!el) continue;
    if (layer.enter) animations.push(...playEntrance(el, layer.enter, stageScale, scrub));
    if (layer.exit) animations.push(el.animate(exitKeyframes(layer.exit, stageScale), phaseTiming(layer.exit, 'exit')));
  }
  return animations;
}

function cancelPreview(): void {
  hero?.dispose();
  hero = null;
  if (previewTimer !== null) window.clearTimeout(previewTimer);
  previewTimer = null;
  previewResources.abort();
  previewResources = new AbortController();
  running.splice(0).forEach((animation) => animation.cancel());
}
watch(
  () => editor.previewToken,
  async () => {
    cancelPreview();
    const signal = previewResources.signal;
    const slide = editor.slide;
    if (!slide || !stageEl.value || window.matchMedia('(prefers-reduced-motion: reduce)').matches)
      return;
    const [effectsModule] = await Promise.all([
      slide.effects?.cinematic || slide.effects?.lightSweep
        ? import('../../../browser/heroEffects').catch(() => null)
        : Promise.resolve(null),
      prepareImages(scroller.value ?? stageEl.value, signal),
      readyFor(editor.document?.fontRefs ?? [], signal),
    ]);
    if (
      signal.aborted ||
      !stageEl.value ||
      document.hidden ||
      window.matchMedia('(prefers-reduced-motion: reduce)').matches
    )
      return;
    const schedule = scheduleSlide(slide);
    const slideEl = stageEl.value.closest<HTMLElement>('.sws-slide');
    if (effectsModule && slideEl && slide.effects) {
      hero = effectsModule.playHeroEffects(slideEl, slide.effects, schedule.durationMs);
    }
    running.push(...animateLayers(stageEl.value, schedule, scale.value));
    previewTimer = window.setTimeout(cancelPreview, schedule.durationMs + 100);
  },
);
watch(() => [editor.slide, editor.device], cancelPreview);

const scrubAnimations: Animation[] = [];
function seekAnimations(timeMs: number): void {
  for (const animation of scrubAnimations) animation.currentTime = timeMs;
}
watch(
  [scrubbing, () => editor.slide, stageEl, scale, () => editor.device],
  async ([active, slide, element, stageScale], _previous, onCleanup) => {
    if (!active || !slide || !element) return;
    cancelPreview();
    const scrub = new AbortController();
    let scrubHero: HeroPlayback | null = null;
    onCleanup(() => {
      scrub.abort();
      scrubHero?.dispose();
      scrubAnimations.splice(0).forEach((animation) => animation.cancel());
    });
    const schedule = scheduleSlide(slide);
    const layers = animateLayers(element, schedule, stageScale, scrub.signal);
    for (const animation of layers) animation.pause();
    scrubAnimations.push(...layers);
    seekAnimations(props.timelineTimeMs ?? 0);
    const slideEl = element.closest<HTMLElement>('.sws-slide');
    if (!slideEl || (!slide.effects?.cinematic && !slide.effects?.lightSweep)) return;
    const effects = await import('../../../browser/heroEffects').catch(() => null);
    if (!effects || scrub.signal.aborted) return;
    scrubHero = effects.playHeroEffects(slideEl, slide.effects, schedule.durationMs, 'scrub');
    for (const animation of scrubHero.animations) animation.pause();
    scrubAnimations.push(...scrubHero.animations);
    seekAnimations(props.timelineTimeMs ?? 0);
  },
  { flush: 'post' },
);
watch(() => props.timelineTimeMs, (timeMs) => {
  if (timeMs !== null) seekAnimations(timeMs);
});

const deviceLabel = computed(
  () => ({ desktop: __('Desktop'), tablet: __('Tablet'), mobile: __('Mobile') })[editor.device],
);
</script>

<template>
  <section class="sws-canvas" :aria-label="__('Canvas')" :aria-busy="!fontsReady">
    <p v-if="!fontsReady" class="sws-canvas__hint" role="status">
      {{ __('Loading local fonts …') }}
    </p>
    <p v-else-if="fontFallback" class="sws-canvas__hint" role="status">
      {{ __('Some local fonts could not be loaded. The system font is used.') }}
    </p>
    <div class="sws-canvas__bar">
      <span class="sws-num">
        {{
          sprintf(
            __('%1$s stage %2$d × %3$d px · %4$s %%'),
            deviceLabel,
            stage.stageWidth,
            stage.stageHeight,
            formatNumber(scale * 100, 0),
          )
        }}
      </span>
      <q-toggle v-model="snapToGrid" dense size="sm" :label="sprintf(__('Grid %d px'), GRID)" />
    </div>
    <div ref="scroller" class="sws-canvas__scroller" @pointerdown.self="editor.clearSelection()">
      <div class="sws-slider sws-canvas__frame" :style="{ width: `${frameWidth}px` }">
        <component :is="'style'" v-if="background?.css">{{ background.css }}</component>
        <div
          class="sws-slide sws-is-active"
          :class="`sws-sl-${editor.slide?.id ?? ''}`"
          :style="{ backgroundColor: background?.color }"
        >
          <img
            v-if="background?.image"
            class="sws-slide__bg"
            :class="`sws-fit-${background.fit}`"
            :style="{ objectPosition: background.position }"
            :src="background.image"
            alt=""
          />
          <div
            ref="stageEl"
            class="sws-stage"
            :style="{ aspectRatio: `${stage.stageWidth} / ${stage.stageHeight}` }"
            @pointerdown.self="editor.clearSelection()"
          >
            <div
              v-for="entry in resolved"
              :key="entry.layer.id"
              class="sws-layer sws-canvas__layer"
              :class="[
                `sws-layer--${entry.layer.type}`,
                {
                  'sws-canvas__layer--overflow': entry.overflow,
                  'sws-canvas__layer--locked': entry.layer.locked,
                },
              ]"
              :style="
                entry.item.layout.visible || scrubbing
                  ? entry.box
                  : { ...entry.box, display: 'block', opacity: '0.25' }
              "
              :data-sws-layer="entry.layer.id"
              @pointerdown="startPointer($event, entry.layer, 'move')"
              @pointermove="onPointerMove"
              @pointerup="onPointerUp"
              @pointercancel="cancelPointer"
              @lostpointercapture="cancelPointer"
            >
              <div class="sws-layer__anim">
                <div class="sws-layer__body" :style="entry.body">
                  <LayerContent :layer="entry.layer" :static-preview="scrubbing" />
                </div>
              </div>
            </div>

            <div
              v-for="sel in scrubbing ? [] : selectionBoxes"
              :key="`sel-${sel.id}`"
              class="sws-canvas__selection"
              :style="sel.box"
              aria-hidden="true"
            >
              <template v-if="selectionBoxes.length === 1 && !sel.layer.locked">
                <span
                  class="sws-canvas__rotate"
                  :title="__('Rotate (Shift: 15° steps)')"
                  @pointerdown="startRotate($event, sel.layer)"
                  @pointermove="onPointerMove"
                  @pointerup="onPointerUp"
                  @pointercancel="cancelPointer"
                  @lostpointercapture="cancelPointer"
                />
                <span
                  v-for="handle in handles"
                  :key="handle"
                  class="sws-canvas__handle"
                  :class="`sws-canvas__handle--${handle}`"
                  @pointerdown="startPointer($event, sel.layer, handle)"
                  @pointermove="onPointerMove"
                  @pointerup="onPointerUp"
                  @pointercancel="cancelPointer"
                  @lostpointercapture="cancelPointer"
                />
              </template>
            </div>
            <div
              v-if="guides.x !== null"
              class="sws-canvas__guide sws-canvas__guide--v"
              :style="{ left: `${(guides.x / stage.stageWidth) * 100}%` }"
            />
            <div
              v-if="guides.y !== null"
              class="sws-canvas__guide sws-canvas__guide--h"
              :style="{ top: `${(guides.y / stage.stageHeight) * 100}%` }"
            />
          </div>
        </div>
      </div>
    </div>
    <p class="sws-canvas__hint">
      {{
        __(
          'Drag to move, handles to resize (Shift keeps the ratio), the round handle rotates (Shift: 15° steps), arrow keys move by 1 px (Shift: 10 px), Esc cancels.',
        )
      }}
    </p>
  </section>
</template>

<style scoped>
.sws-canvas {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}
.sws-canvas__bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  font-size: 13px;
  color: var(--sws-muted);
}
.sws-canvas__scroller {
  overflow: auto;
  padding: 16px;
  border-radius: var(--sws-radius);
  border: 1px solid var(--sws-border);
  background:
    conic-gradient(
        var(--sws-surface-3) 25%,
        transparent 0 50%,
        var(--sws-surface-3) 0 75%,
        transparent 0
      )
      0 0 / 20px 20px,
    var(--sws-surface-2);
}
.sws-canvas__frame {
  margin: 0 auto;
  box-shadow: var(--sws-shadow-2);
  user-select: none;
  touch-action: none;
}
.sws-canvas__frame .sws-slide {
  overflow: visible;
}
.sws-canvas__layer {
  cursor: move;
}
.sws-canvas__layer--locked {
  cursor: default;
}
.sws-canvas__layer--overflow {
  outline: 2px dashed var(--sws-danger);
  outline-offset: -1px;
}
.sws-canvas__selection {
  position: absolute;
  pointer-events: none;
  outline: 2px solid var(--sws-primary);
  outline-offset: 0;
  z-index: 5;
}
.sws-canvas__handle {
  position: absolute;
  width: 12px;
  height: 12px;
  margin: -6px 0 0 -6px;
  border-radius: 3px;
  border: 2px solid var(--sws-primary);
  background: #fff;
  pointer-events: auto;
}
.sws-canvas__rotate {
  position: absolute;
  left: 50%;
  top: -28px;
  width: 14px;
  height: 14px;
  margin-left: -7px;
  border-radius: 50%;
  border: 2px solid var(--sws-primary);
  background: #fff;
  cursor: grab;
  pointer-events: auto;
}
.sws-canvas__rotate::after {
  content: '';
  position: absolute;
  left: 50%;
  top: 100%;
  width: 1px;
  height: 14px;
  background: var(--sws-primary);
}
.sws-canvas__handle--nw {
  left: 0;
  top: 0;
  cursor: nwse-resize;
}
.sws-canvas__handle--n {
  left: 50%;
  top: 0;
  cursor: ns-resize;
}
.sws-canvas__handle--ne {
  left: 100%;
  top: 0;
  cursor: nesw-resize;
}
.sws-canvas__handle--e {
  left: 100%;
  top: 50%;
  cursor: ew-resize;
}
.sws-canvas__handle--se {
  left: 100%;
  top: 100%;
  cursor: nwse-resize;
}
.sws-canvas__handle--s {
  left: 50%;
  top: 100%;
  cursor: ns-resize;
}
.sws-canvas__handle--sw {
  left: 0;
  top: 100%;
  cursor: nesw-resize;
}
.sws-canvas__handle--w {
  left: 0;
  top: 50%;
  cursor: ew-resize;
}
.sws-canvas__guide {
  position: absolute;
  z-index: 6;
  pointer-events: none;
  background: #ec4899;
}
.sws-canvas__guide--v {
  top: 0;
  bottom: 0;
  width: 1px;
}
.sws-canvas__guide--h {
  left: 0;
  right: 0;
  height: 1px;
}
.sws-canvas__hint {
  font-size: 12px;
  color: var(--sws-muted);
}
</style>

<style scoped>
.sws-canvas {
  gap: 0;
}
.sws-canvas__bar {
  padding: 4px 12px;
  font-size: 11px;
  border-bottom: 1px solid var(--sws-border);
}
.sws-canvas__scroller {
  flex: 1;
  min-height: 0;
  border: 0;
  border-radius: 0;
  padding: 24px;
  background: var(--sws-surface-2);
  align-content: center;
}
.sws-canvas__hint {
  padding: 5px 12px;
  margin: 0;
  font-size: 11px;
  border-top: 1px solid var(--sws-border);
}
</style>
