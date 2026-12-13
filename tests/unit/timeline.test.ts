import { readFileSync } from 'node:fs';
import { createPinia } from 'pinia';
import { Quasar } from 'quasar';
import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clipEdit } from '@editor/document/timeline';
import TimelinePanel from '@editor/features/editor/TimelinePanel.vue';
import { useEditorStore } from '@editor/stores/editor';
import type { LayerAnimation, SliderDocument } from '@shared/types';

const documentFixture = (): SliderDocument =>
  JSON.parse(readFileSync('tests/fixtures/documents/valid/effects.json', 'utf8'));

const fade = {
  preset: 'fade',
  startMs: 100,
  durationMs: 500,
  easing: 'linear',
  distance: 0,
} as const;
const animation: LayerAnimation = {
  enter: fade,
  exit: { ...fade, mode: 'timed', startMs: 1000 },
};

describe('timeline clip edits', () => {
  it('preserves length when moving and constrains adjacent phases and schema limits', () => {
    expect(clipEdit(animation, 'enter', 'startMs', 870)).toMatchObject({
      startMs: 500,
      durationMs: 500,
    });
    expect(clipEdit(animation, 'enter', 'durationMs', 3000)?.durationMs).toBe(900);
    expect(clipEdit(animation, 'exit', 'startMs', 25)?.startMs).toBe(600);
    expect(clipEdit(animation, 'exit', 'startMs', 60001)?.startMs).toBe(60000);
    expect(clipEdit(animation, 'exit', 'durationMs', 10001)?.durationMs).toBe(10000);
    expect(clipEdit(animation, 'exit', 'durationMs', 60.9)?.durationMs).toBe(61);
    expect(clipEdit(animation, 'enter', 'durationMs', -10)?.durationMs).toBe(0);
  });

  it('rejects non-numeric edits and leaves a slide-end exit unscheduled', () => {
    expect(clipEdit(animation, 'enter', 'startMs', NaN)).toBeNull();
    expect(
      clipEdit({ ...animation, exit: { mode: 'slide-end' } }, 'exit', 'startMs', 500),
    ).toBeNull();
    expect(
      clipEdit({ ...animation, enter: { ...fade, startMs: 60000 } }, 'exit', 'startMs', 60000),
    ).toBeNull();
  });
});

describe('editor timeline', () => {
  beforeEach(() => {
    const media = {
      matches: false,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    };
    vi.stubGlobal('matchMedia', () => media);
  });
  afterEach(() => vi.unstubAllGlobals());

  function render() {
    const pinia = createPinia();
    const store = useEditorStore(pinia);
    store.document = documentFixture();
    const panel = mount(TimelinePanel, {
      props: { timeMs: null },
      global: { plugins: [pinia, Quasar] },
    });
    return {
      panel,
      store,
      close: () => {
        panel.unmount();
        store.cancelAutosave();
      },
    };
  }

  it('seeks, zooms and closes without editing the document', async () => {
    const { panel, store, close } = render();
    try {
      await panel.get('button[aria-controls]').trigger('click');
      const grid = panel.get('.sws-timeline__grid');
      expect(grid.attributes('style')).toContain('--track-width: 480px');
      await panel.get('select').setValue('2');
      expect(grid.attributes('style')).toContain('--track-width: 960px');
      const playhead = panel.get('input[type=range]');
      await playhead.setValue('1250');
      expect(panel.emitted('seek')?.at(-1)).toEqual([1250]);
      await panel.setProps({ timeMs: 1250 });
      await playhead.trigger('keydown', { key: 'ArrowRight', shiftKey: true });
      expect(panel.emitted('seek')?.at(-1)).toEqual([2250]);
      await panel.get('button[aria-controls]').trigger('click');
      expect(panel.emitted('seek')?.at(-1)).toEqual([null]);
      expect(store.canUndo).toBe(false);
    } finally {
      close();
    }
  });

  it('copies an animation to another layer and supports exact timing with undo and redo', async () => {
    const { panel, store, close } = render();
    const button = (label: string) => {
      const found = panel.findAll('button').find((control) => control.text() === label);
      if (!found) throw new Error('Missing timeline control: ' + label);
      return found;
    };
    try {
      await panel.get('button[aria-controls]').trigger('click');
      await panel.get('button[aria-label="Button · Exit"]').trigger('click');
      await panel.get('input[type=number]').setValue('100');
      expect(store.selectedLayer?.animation.exit).toMatchObject({ startMs: 900 });

      await button('Copy animation').trigger('click');
      await button('Überschrift').trigger('click');
      await button('Paste animation').trigger('click');
      expect(store.selectedLayer?.animation).toMatchObject({
        enter: { preset: 'reveal-circle' },
        exit: { mode: 'timed', startMs: 900 },
      });
      store.undo();
      expect(store.selectedLayer?.animation).toMatchObject({
        enter: { preset: 'reveal-left' },
        exit: { mode: 'slide-end' },
      });
      store.redo();
      expect(store.selectedLayer?.animation.exit).toMatchObject({ mode: 'timed', startMs: 900 });
    } finally {
      close();
    }
  });

  it('prevents pasting a text entrance onto a button', async () => {
    const { panel, store, close } = render();
    try {
      await panel.get('button[aria-controls]').trigger('click');
      await panel.get('button[aria-label="Überschrift · Entrance"]').trigger('click');
      store.updateLayer(store.selectedLayer?.id ?? '', (draft) => {
        draft.animation.enter.preset = 'chars-fly';
      });
      await nextTick();
      await panel.findAll('button').find((control) => control.text() === 'Copy animation')?.trigger('click');
      await panel.get('button[aria-label="Button · Exit"]').trigger('click');
      const paste = panel.findAll('button').find((control) => control.text() === 'Paste animation');
      expect(paste?.attributes('disabled')).toBeDefined();
    } finally {
      close();
    }
  });

  it('commits a drag once and discards pointer cancellation without touching the document', async () => {
    const { panel, store, close } = render();
    try {
      await panel.get('button[aria-controls]').trigger('click');
      const clip = panel.get('button[aria-label="Überschrift · Entrance"]').element as HTMLElement;
      const handle = panel.get(
        '.sws-timeline__clip-button[aria-label="Überschrift · Entrance"] + span',
      ).element as HTMLElement;
      function pointer(target: HTMLElement, type: string, x: number): void {
        target.setPointerCapture ??= vi.fn();
        target.hasPointerCapture ??= () => true;
        target.releasePointerCapture ??= vi.fn();
        const event = new MouseEvent(type, { bubbles: true, button: 0, clientX: x });
        Object.assign(event, { pointerId: 1, isPrimary: true });
        target.dispatchEvent(event);
      }
      pointer(clip, 'pointerdown', 10);
      pointer(clip, 'pointermove', 26);
      pointer(clip, 'pointermove', 42);
      expect(store.selectedLayer?.animation.enter.startMs).toBe(0);
      pointer(clip, 'pointerup', 42);
      expect(store.selectedLayer?.animation.enter.startMs).toBe(400);
      await nextTick();
      pointer(handle, 'pointerdown', 82);
      pointer(handle, 'pointermove', 122);
      pointer(handle, 'pointercancel', 122);
      expect(store.selectedLayer?.animation.enter.durationMs).toBe(500);
      store.undo();
      expect(store.selectedLayer?.animation.enter.startMs).toBe(0);
      expect(store.canUndo).toBe(false);
    } finally {
      close();
    }
  });

  it('adds default entrance and exit phases and uses the actual duration of a longer slide', async () => {
    const { panel, store, close } = render();
    try {
      store.updateLayer('headline', (layer) => {
        layer.animation.enter.preset = 'none';
      });
      const click = async (label: string): Promise<void> => {
        const control = panel.findAll('button').find((item) => item.text() === label);
        if (!control) throw new Error('Missing timeline control: ' + label);
        await control.trigger('click');
      };
      await panel.get('button[aria-controls]').trigger('click');
      await click('Überschrift');
      await click('Add entrance');
      await click('Add exit');
      expect(store.selectedLayer?.animation).toMatchObject({
        enter: { preset: 'fade', startMs: 0, durationMs: 600 },
        exit: { mode: 'timed', preset: 'fade', startMs: 5600, durationMs: 400 },
      });
      store.selectSlide('slide-two');
      await nextTick();
      expect(panel.get('input[type=range]').attributes('max')).toBe('7200');
    } finally {
      close();
    }
  });
});
