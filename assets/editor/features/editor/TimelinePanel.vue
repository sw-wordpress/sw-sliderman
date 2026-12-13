<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, useId, watch } from 'vue';
import { LIMITS } from '@shared/limits';
import { effectiveSlideDurationMs } from '@shared/schedule';
import { isTextEntrance, type AnimationPhase, type Layer, type LayerAnimation } from '@shared/types';
import {
  clipBounds,
  clipEdit,
  clipPhase,
  type ClipField,
  type ClipKind,
} from '@editor/document/timeline';
import { __, sprintf } from '@editor/i18n';
import { useEditorStore } from '@editor/stores/editor';
import { formatNumber, intlLocale } from '@editor/utils/format';

const props = defineProps<{ timeMs: number | null }>();
const emit = defineEmits<{ seek: [timeMs: number | null] }>();
const editor = useEditorStore();
const open = ref(false);
const bodyId = useId();
const scroll = ref<HTMLElement | null>(null);
const ruler = ref<HTMLElement | null>(null);
const zoom = ref(1);
const kind = ref<ClipKind>('enter');
const clipboard = shallowRef<LayerAnimation | null>(null);
const kinds: readonly ClipKind[] = ['enter', 'exit'];
const fields: readonly ClipField[] = ['startMs', 'durationMs'];
const kindLabel = (value: ClipKind) => (value === 'enter' ? __('Entrance') : __('Exit'));
const fieldLabel = (field: ClipField) =>
  field === 'startMs' ? __('Start (ms)') : __('Duration (ms)');
const secondsFormat = __('%s s');
const timeFormatter = new Intl.NumberFormat(intlLocale(), { maximumFractionDigits: 3 });
const seconds = (timeMs: number) => sprintf(secondsFormat, timeFormatter.format(timeMs / 1000));

const layers = computed(() => [...(editor.slide?.layers ?? [])].reverse());
const durationMs = computed(() => (editor.slide ? effectiveSlideDurationMs(editor.slide) : 0));
const playhead = computed(() => Math.min(props.timeMs ?? 0, durationMs.value));
const scale = computed(() => Math.max(0.08, 320 / Math.max(1, durationMs.value)) * zoom.value);
const tickStep = computed(
  () => [100, 250, 500, 1000, 2000, 5000, 10000].find((ms) => ms * scale.value >= 48) ?? 10000,
);
const selected = computed(() => editor.selectedLayer);
const selectedPhase = computed(() => {
  const phase = selected.value && clipPhase(selected.value.animation, kind.value);
  return phase?.preset === 'none' ? null : phase;
});

interface Drag {
  readonly pointerId: number;
  readonly target: HTMLElement;
  readonly layer: Layer;
  readonly kind: ClipKind;
  readonly field: ClipField;
  readonly originX: number;
  readonly scale: number;
  readonly initial: AnimationPhase;
  readonly value: AnimationPhase;
}
const drag = shallowRef<Drag | null>(null);
const timelineEnd = computed(() => {
  const clip = drag.value?.value;
  return Math.max(durationMs.value, clip ? clip.startMs + clip.durationMs : 0);
});
const ticks = computed(() =>
  Array.from({ length: Math.floor(timelineEnd.value / tickStep.value) + 1 }, (_, index) => {
    const timeMs = index * tickStep.value;
    return { timeMs, left: timeMs * scale.value + 'px', label: seconds(timeMs) };
  }),
);
const tracks = computed(() =>
  layers.value.map((layer) => ({
    layer,
    clips: kinds.flatMap((clipKind) => {
      const phase = clip(layer, clipKind);
      if (!phase) return [];
      const label = kindLabel(clipKind);
      return [
        {
          clipKind,
          phase,
          label,
          name: sprintf(__('%1$s · %2$s'), layer.name, label),
          title: sprintf(__('%1$s · %2$s'), label, seconds(phase.startMs)),
        },
      ];
    }),
  })),
);

function clip(layer: Layer, clipKind: ClipKind): AnimationPhase | null {
  if (drag.value?.layer.id === layer.id && drag.value.kind === clipKind) return drag.value.value;
  const phase = clipPhase(layer.animation, clipKind);
  return phase?.preset === 'none' ? null : phase;
}

function selectLayer(layer: Layer, clipKind?: ClipKind): void {
  editor.selectLayer(layer.id);
  kind.value = clipKind ?? (clip(layer, 'enter') ? 'enter' : 'exit');
}

function applyTiming(layer: Layer, clipKind: ClipKind, phase: AnimationPhase): void {
  const previous = clipPhase(layer.animation, clipKind);
  if (
    layer.locked ||
    !previous ||
    (previous.startMs === phase.startMs && previous.durationMs === phase.durationMs)
  )
    return;
  editor.updateLayer(layer.id, (draft) => {
    if (clipKind === 'enter') draft.animation.enter = phase;
    else draft.animation.exit = { ...phase, mode: 'timed' };
  });
}

function startDrag(
  event: PointerEvent,
  layer: Layer,
  clipKind: ClipKind,
  field: ClipField,
  phase: AnimationPhase,
): void {
  if (event.button !== 0 || !event.isPrimary || drag.value) return;
  selectLayer(layer, clipKind);
  if (layer.locked || !(event.currentTarget instanceof HTMLElement)) return;
  pause();
  event.currentTarget.setPointerCapture(event.pointerId);
  window.addEventListener('keydown', cancelOnEscape, true);
  drag.value = {
    pointerId: event.pointerId,
    target: event.currentTarget,
    layer,
    kind: clipKind,
    field,
    originX: event.clientX,
    scale: scale.value,
    initial: phase,
    value: phase,
  };
}

function moveDrag(event: PointerEvent): void {
  const current = drag.value;
  if (!current || current.pointerId !== event.pointerId) return;
  const step = event.altKey ? 1 : 50;
  const delta = Math.round((event.clientX - current.originX) / current.scale / step) * step;
  const value = clipEdit(
    current.layer.animation,
    current.kind,
    current.field,
    current.initial[current.field] + delta,
  );
  if (value) drag.value = { ...current, value };
}

function cancelDrag(): void {
  const current = drag.value;
  drag.value = null;
  window.removeEventListener('keydown', cancelOnEscape, true);
  if (current?.target.hasPointerCapture(current.pointerId))
    current.target.releasePointerCapture(current.pointerId);
}

function cancelOnEscape(event: KeyboardEvent): void {
  if (event.key !== 'Escape') return;
  event.stopImmediatePropagation();
  cancelDrag();
}

function endDrag(event: PointerEvent, commit: boolean): void {
  if (drag.value?.pointerId !== event.pointerId) return;
  if (commit) moveDrag(event);
  const current = drag.value;
  cancelDrag();
  if (commit && current) applyTiming(current.layer, current.kind, current.value);
}

function changeTiming(event: Event, layer: Layer, field: ClipField): void {
  if (!(event.target instanceof HTMLInputElement)) return;
  const phase = clipEdit(layer.animation, kind.value, field, event.target.valueAsNumber);
  if (phase) applyTiming(layer, kind.value, phase);
  event.target.value = String((phase ?? clipPhase(layer.animation, kind.value))?.[field] ?? '');
}

const addEntrance = computed(() => {
  const layer = selected.value;
  if (!layer || layer.locked || layer.animation.enter.preset !== 'none') return null;
  const phase = clipEdit(layer.animation, 'enter', 'durationMs', 600);
  return phase && phase.durationMs > 0 ? { ...phase, preset: 'fade' as const } : null;
});
const addExit = computed(() => {
  const layer = selected.value;
  if (!layer || layer.locked || layer.animation.exit.mode === 'timed') return null;
  const enterEnd = layer.animation.enter.startMs + layer.animation.enter.durationMs;
  if (enterEnd > LIMITS.animationStartMaxMs) return null;
  return {
    mode: 'timed' as const,
    preset: 'fade' as const,
    startMs: Math.min(LIMITS.animationStartMaxMs, Math.max(enterEnd, durationMs.value - 400)),
    durationMs: 400,
    easing: 'ease-in' as const,
    distance: 40,
  };
});

function addClip(layer: Layer, clipKind: ClipKind): void {
  const entrance = addEntrance.value;
  const exit = addExit.value;
  editor.updateLayer(layer.id, (draft) => {
    if (clipKind === 'enter' && entrance) draft.animation.enter = entrance;
    if (clipKind === 'exit' && exit) draft.animation.exit = exit;
  });
  kind.value = clipKind;
}

function copyAnimation(layer: Layer): void {
  clipboard.value = { enter: { ...layer.animation.enter }, exit: { ...layer.animation.exit } };
}

function canPaste(layer: Layer): boolean {
  const animation = clipboard.value;
  return !!animation && !layer.locked && (layer.type === 'text' || !isTextEntrance(animation.enter.preset));
}

function pasteAnimation(layer: Layer): void {
  const animation = clipboard.value;
  if (!animation || !canPaste(layer)) return;
  editor.updateLayer(layer.id, (draft) => {
    draft.animation = { enter: { ...animation.enter }, exit: { ...animation.exit } };
  });
  kind.value = animation.enter.preset === 'none' ? 'exit' : 'enter';
}

const playing = ref(false);
const reducedMotion = ref(false);
let frame: number | null = null;
function pause(): void {
  if (frame !== null) window.cancelAnimationFrame(frame);
  frame = null;
  playing.value = false;
}

function seek(timeMs: number | null): void {
  pause();
  emit('seek', timeMs === null ? null : Math.max(0, Math.min(durationMs.value, timeMs)));
}

function readPlayhead(event: Event): void {
  if (event.target instanceof HTMLInputElement) seek(event.target.valueAsNumber);
}

function seekByKey(event: KeyboardEvent): void {
  const direction = ['ArrowRight', 'ArrowUp'].includes(event.key) ? 1 : -1;
  if (!['ArrowRight', 'ArrowUp', 'ArrowLeft', 'ArrowDown'].includes(event.key)) return;
  event.preventDefault();
  seek(playhead.value + direction * (event.altKey ? 1 : event.shiftKey ? 1000 : 50));
}

function play(): void {
  if (reducedMotion.value || document.hidden || !durationMs.value) return;
  const start = playhead.value < durationMs.value ? playhead.value : 0;
  const origin = performance.now();
  playing.value = true;
  emit('seek', start);
  const step = (now: number): void => {
    const next = Math.min(durationMs.value, Math.round(start + now - origin));
    emit('seek', next);
    if (next >= durationMs.value) pause();
    else frame = window.requestAnimationFrame(step);
  };
  frame = window.requestAnimationFrame(step);
}

function toggle(): void {
  open.value = !open.value;
  if (!open.value) {
    cancelDrag();
    seek(null);
  }
}

watch(() => editor.document, cancelDrag);
watch(
  () => props.timeMs,
  (value) => {
    if (value === null) pause();
  },
);
watch(
  playhead,
  (timeMs) => {
    const element = scroll.value;
    if (!ruler.value || !element || props.timeMs === null || drag.value) return;
    const labelWidth = ruler.value.offsetLeft;
    const position = labelWidth + timeMs * scale.value;
    if (position > element.scrollLeft + element.clientWidth - 10) {
      element.scrollLeft = position - element.clientWidth + 10;
    } else if (position < element.scrollLeft + labelWidth) {
      element.scrollLeft = position - labelWidth;
    }
  },
  { flush: 'post' },
);

function onTrackKey(event: KeyboardEvent): void {
  if (event.key.startsWith('Arrow') || event.key === 'Delete' || event.key === 'Backspace') {
    event.stopPropagation();
  }
}
watch(durationMs, (value) => {
  if (props.timeMs !== null && props.timeMs > value) seek(value);
});

function onVisibility(): void {
  if (document.hidden) pause();
}
let motion: MediaQueryList | undefined;
function onMotion(): void {
  reducedMotion.value = motion?.matches ?? false;
  if (reducedMotion.value) pause();
}
onMounted(() => {
  motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  onMotion();
  motion.addEventListener('change', onMotion);
  document.addEventListener('visibilitychange', onVisibility);
});
onBeforeUnmount(() => {
  pause();
  cancelDrag();
  motion?.removeEventListener('change', onMotion);
  document.removeEventListener('visibilitychange', onVisibility);
});
</script>

<template>
  <section class="sws-timeline" :aria-label="__('Timeline')" @keydown="onTrackKey">
    <div class="sws-timeline__header">
      <q-btn
        dense
        flat
        no-caps
        :icon="open ? 'r_expand_more' : 'r_chevron_right'"
        :label="__('Timeline')"
        :aria-expanded="open"
        :aria-controls="bodyId"
        @click="toggle"
      />
      <template v-if="open">
        <q-btn
          dense
          flat
          round
          :icon="playing ? 'r_pause' : 'r_play_arrow'"
          :disable="reducedMotion"
          :aria-label="playing ? __('Pause timeline') : __('Play timeline')"
          :title="playing ? __('Pause timeline') : __('Play timeline')"
          @click="playing ? pause() : play()"
        />
        <q-btn
          dense
          flat
          round
          icon="r_stop"
          :disable="timeMs === null"
          :aria-label="__('Return to editing')"
          :title="__('Return to editing')"
          @click="seek(null)"
        />
        <span class="sws-timeline__position sws-num"
          >{{ seconds(playhead) }} / {{ seconds(durationMs) }}</span
        >
        <label class="sws-timeline__zoom">
          {{ __('Timeline zoom') }}
          <select v-model.number="zoom" :disabled="drag !== null">
            <option v-for="level in [0.5, 1, 2, 4]" :key="level" :value="level">
              {{ sprintf(__('%s %%'), formatNumber(level * 100, 0)) }}
            </option>
          </select>
        </label>
      </template>
    </div>
    <div v-if="open" :id="bodyId">
      <div ref="scroll" class="sws-timeline__scroll" dir="ltr">
        <div
          class="sws-timeline__grid"
          :style="{
            '--track-width': timelineEnd * scale + 'px',
            '--tick-width': tickStep * scale + 'px',
          }"
        >
          <div class="sws-timeline__labels sws-timeline__ruler">{{ __('Layers') }}</div>
          <div ref="ruler" class="sws-timeline__lane sws-timeline__ruler">
            <span
              v-for="tick in ticks"
              :key="tick.timeMs"
              class="sws-timeline__tick sws-num"
              :style="{ left: tick.left }"
              aria-hidden="true"
            >
              {{ tick.label }}
            </span>
            <input
              class="sws-timeline__playhead-input"
              type="range"
              :aria-label="__('Playhead')"
              :aria-valuetext="seconds(playhead)"
              min="0"
              :max="durationMs"
              :value="playhead"
              @input="readPlayhead"
              @keydown="seekByKey"
            />
          </div>
          <template v-for="{ layer, clips } in tracks" :key="layer.id">
            <button
              type="button"
              dir="auto"
              class="sws-timeline__labels sws-timeline__layer"
              :aria-pressed="selected?.id === layer.id"
              :title="layer.name"
              @click="selectLayer(layer)"
            >
              {{ layer.name }}
            </button>
            <div
              class="sws-timeline__lane"
              :class="{ 'sws-timeline__lane--selected': selected?.id === layer.id }"
            >
              <div
                v-for="{ clipKind, phase, label, name, title } in clips"
                :key="clipKind"
                class="sws-timeline__clip"
                :class="'sws-timeline__clip--' + clipKind"
                :style="{
                  left: phase.startMs * scale + 'px',
                  width: Math.max(4, phase.durationMs * scale) + 'px',
                }"
              >
                <button
                  type="button"
                  class="sws-timeline__clip-button"
                  :aria-pressed="selected?.id === layer.id && kind === clipKind"
                  :aria-label="name"
                  :title="title"
                  @click="selectLayer(layer, clipKind)"
                  @pointerdown="startDrag($event, layer, clipKind, 'startMs', phase)"
                  @pointermove="moveDrag"
                  @pointerup="endDrag($event, true)"
                  @pointercancel="endDrag($event, false)"
                  @lostpointercapture="endDrag($event, false)"
                >
                  {{ label }}
                </button>
                <span
                  v-if="!layer.locked"
                  class="sws-timeline__resize"
                  aria-hidden="true"
                  @pointerdown="startDrag($event, layer, clipKind, 'durationMs', phase)"
                  @pointermove="moveDrag"
                  @pointerup="endDrag($event, true)"
                  @pointercancel="endDrag($event, false)"
                  @lostpointercapture="endDrag($event, false)"
                />
              </div>
            </div>
          </template>
          <div
            v-if="timeMs !== null"
            class="sws-timeline__playhead"
            :style="{ left: playhead * scale + 'px' }"
            aria-hidden="true"
          />
        </div>
      </div>
      <div v-if="selected" class="sws-timeline__tools">
        <template v-if="selectedPhase">
          <strong>{{ kindLabel(kind) }}</strong>
          <label v-for="field in fields" :key="field">
            {{ fieldLabel(field) }}
            <input
              type="number"
              step="1"
              :value="selectedPhase[field]"
              :min="clipBounds(selected.animation, kind, field)?.min"
              :max="clipBounds(selected.animation, kind, field)?.max"
              :disabled="
                selected.locked || drag !== null || !clipBounds(selected.animation, kind, field)
              "
              @change="changeTiming($event, selected, field)"
              @keyup.enter="($event.target as HTMLInputElement).blur()"
            />
          </label>
        </template>
        <q-btn
          v-if="addEntrance"
          dense
          flat
          no-caps
          :disable="drag !== null"
          :label="__('Add entrance')"
          @click="addClip(selected, 'enter')"
        />
        <q-btn
          v-if="addExit"
          dense
          flat
          no-caps
          :disable="drag !== null"
          :label="__('Add exit')"
          @click="addClip(selected, 'exit')"
        />
        <q-btn dense flat no-caps :label="__('Copy animation')" @click="copyAnimation(selected)" />
        <q-btn
          dense
          flat
          no-caps
          :disable="!canPaste(selected) || drag !== null"
          :label="__('Paste animation')"
          @click="pasteAnimation(selected)"
        />
      </div>
      <p v-if="layers.length === 0" class="sws-timeline__empty">
        {{ __('Add a layer to edit its animation.') }}
      </p>
    </div>
    <div v-else :id="bodyId" hidden />
  </section>
</template>

<style scoped>
.sws-timeline {
  flex: none;
  min-width: 0;
  border-top: 1px solid var(--sws-border);
  background: var(--sws-surface);
  color: var(--sws-text);
  font-size: 12px;
}
.sws-timeline__header,
.sws-timeline__tools {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 10px;
  padding: 3px 10px;
}
.sws-timeline__zoom {
  margin-inline-start: auto;
}
.sws-timeline__position {
  white-space: nowrap;
}
.sws-timeline__tools input {
  inline-size: 6em;
}
.sws-timeline__scroll {
  overflow: auto;
  max-height: min(23dvh, 250px);
  min-height: 34px;
}
.sws-timeline__grid {
  --label-width: clamp(92px, 16vw, 148px);
  display: grid;
  position: relative;
  width: max-content;
  grid-template-columns: var(--label-width) var(--track-width);
  grid-auto-rows: 31px;
  padding-inline-end: 50px;
}
.sws-timeline__labels {
  position: sticky;
  left: 0;
  z-index: 3;
  display: block;
  padding: 5px 9px;
  background: var(--sws-surface-2);
  border: 0;
  border-right: 1px solid var(--sws-border);
  border-bottom: 1px solid var(--sws-border);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: inherit;
  text-align: start;
}
.sws-timeline__layer {
  cursor: pointer;
}
.sws-timeline__layer[aria-pressed='true'] {
  background: var(--sws-primary-soft);
  font-weight: 700;
}
.sws-timeline__lane {
  position: relative;
  background-image: repeating-linear-gradient(
    to right,
    var(--sws-border) 0 1px,
    transparent 1px var(--tick-width)
  );
  border-bottom: 1px solid var(--sws-border);
}
.sws-timeline__lane--selected {
  background-color: var(--sws-primary-soft);
}
.sws-timeline__ruler {
  position: sticky;
  top: 0;
  z-index: 2;
  background-color: var(--sws-surface-2);
}
.sws-timeline__labels.sws-timeline__ruler {
  z-index: 4;
  font-weight: 600;
}
.sws-timeline__tick {
  position: absolute;
  top: 4px;
  padding-inline-start: 4px;
  white-space: nowrap;
  color: var(--sws-muted);
  pointer-events: none;
}
.sws-timeline__playhead-input {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  margin: 0;
  opacity: 0;
  cursor: ew-resize;
}
.sws-timeline__ruler:focus-within {
  outline: 2px solid var(--sws-focus);
  outline-offset: -2px;
}
.sws-timeline__playhead {
  position: absolute;
  top: 0;
  bottom: 0;
  margin-left: var(--label-width);
  border-left: 2px solid var(--sws-primary);
  z-index: 2;
  pointer-events: none;
}
.sws-timeline__clip {
  position: absolute;
  top: 4px;
  height: 22px;
}
.sws-timeline__clip-button {
  inline-size: 100%;
  height: 100%;
  padding: 0 3px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: start;
  border: 1px solid var(--sws-primary);
  border-radius: 3px;
  background: var(--sws-primary-bg);
  color: var(--sws-primary-text);
  cursor: grab;
  touch-action: none;
}
.sws-timeline__clip--exit .sws-timeline__clip-button {
  border-color: var(--sws-accent);
  background: var(--sws-surface-3);
  color: var(--sws-text);
}
.sws-timeline__clip-button[aria-pressed='true'] {
  box-shadow: inset 0 0 0 1px currentColor;
  font-weight: 700;
}
.sws-timeline__resize {
  position: absolute;
  top: 0;
  right: 0;
  width: min(7px, 40%);
  height: 100%;
  border-left: 1px solid currentColor;
  cursor: ew-resize;
  touch-action: none;
}
.sws-timeline__layer:focus-visible,
.sws-timeline__clip-button:focus-visible {
  outline: 2px solid var(--sws-focus);
  outline-offset: -2px;
}
.sws-timeline__empty {
  margin: 6px 10px;
}
</style>
