import { watch } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { layerBox } from '@editor/document/ops';
import { validateDocument } from '@shared/validate';
import type { SliderDocument } from '@shared/types';
import { fixture } from './fixtures';

/**
 * Save coordination (CODE-STYLE 12.2): a late save response must not mark newer edits as saved,
 * a 409 keeps the local document, and saves never run concurrently.
 */
const api = vi.hoisted(() => ({ get: vi.fn(), save: vi.fn(), publish: vi.fn() }));
vi.mock('@editor/api', () => ({ sliders: api, fonts: {} }));
vi.mock('@editor/config', () => ({
  getConfig: () => ({ siteId: 1, userId: 1, locale: 'en_US', capabilities: [] }),
  can: () => true,
}));

const { useEditorStore } = await import('@editor/stores/editor');

function doc(): SliderDocument {
  const result = validateDocument(fixture('documents/valid/basic.json'));
  if (!result.ok) throw new Error('fixture');
  return result.document;
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
}

describe('editor store saving', () => {
  beforeEach(async () => {
    setActivePinia(createPinia());
    window.localStorage.clear();
    api.get.mockResolvedValue({
      id: 7,
      title: 'T',
      status: 'unpublished',
      version: 3,
      modifiedGmt: '',
      publishedGmt: null,
      shortcode: '',
      document: doc(),
      media: {},
      published: null,
    });
    api.save.mockReset();
    await useEditorStore().load(7);
  });

  it('coalesces validation and recovery and never recreates a saved copy', async () => {
    vi.useFakeTimers();
    const editor = useEditorStore();
    const write = vi.spyOn(Storage.prototype, 'setItem');
    try {
      editor.updateDocument((d) => (d.settings.maxWidth = 1));
      editor.setTitle('Latest');
      expect(editor.issues).toHaveLength(0);
      expect(write).not.toHaveBeenCalled();
      vi.advanceTimersByTime(250);
      expect(editor.issues.length).toBeGreaterThan(0);
      expect(write).not.toHaveBeenCalled();
      vi.advanceTimersByTime(150);
      expect(write).toHaveBeenCalledTimes(1);
      expect(JSON.parse(write.mock.calls[0]?.[1] ?? '{}')).toMatchObject({ title: 'Latest' });
      editor.updateDocument((d) => (d.settings.maxWidth = 1440));
      api.save.mockResolvedValueOnce({ status: 'saved', version: 4 });
      await editor.save();
      vi.advanceTimersByTime(500);
      expect(editor.issues).toHaveLength(0);
      expect(localStorage.length).toBe(0);
    } finally {
      editor.cancelAutosave();
      write.mockRestore();
      vi.useRealTimers();
    }
  });

  it('applies alignment to the entire selection with one document change', () => {
    const editor = useEditorStore();
    editor.addLayer('text');
    editor.selectAllLayers();
    expect(editor.selectedLayers.length).toBeGreaterThan(1);
    const changed = vi.fn();
    const stop = watch(() => editor.document, changed, { flush: 'sync' });
    editor.alignSelected('left');
    stop();
    editor.cancelAutosave();
    expect(changed).toHaveBeenCalledTimes(1);
  });

  it.each([1, 10, 30])('previews five layers in %i slides without changing the draft', (count) => {
    const editor = useEditorStore();
    editor.updateDocument((draft) => {
      const slide = draft.slides[0];
      const layer = slide?.layers[0];
      if (!slide || !layer) throw new Error('Empty fixture');
      draft.slides = Array.from({ length: count }, (_, i) => ({
        ...slide, id: `slide-${i}`,
        layers: Array.from({ length: 10 }, (_, j) => ({
          ...structuredClone(layer), id: `layer-${i}-${j}`,
        })),
      }));
    });
    const before = editor.document;
    expect(validateDocument(before).ok).toBe(true);
    const boxes = new Map(Array.from({ length: 5 }, (_, i) =>
      [`layer-0-${i}`, { left: 200, top: 100, width: 100, height: 100 }] as const,
    ));
    const preview = editor.previewTransforms(boxes, false);
    expect(preview.size).toBe(5);
    expect(editor.document).toBe(before);
    editor.commitTransforms(preview);
    expect(editor.slide?.layers[0]).toBe(preview.get('layer-0-0'));
    expect(editor.slide?.layers[5]).toBe(before?.slides[0]?.layers[5]);
    if (count > 1) expect(editor.document?.slides[1]).toBe(before?.slides[1]);
    editor.undo();
    expect(editor.document).toBe(before);
    editor.finishEditing();
  });

  it('keeps effects and masks through undo, redo, duplication and saving', async () => {
    const editor = useEditorStore();
    const slide = editor.document?.slides[0];
    if (!slide) throw new Error('slide');
    editor.updateSlide(slide.id, (s) => {
      s.effects = { cinematic: true, lightSweep: true };
      if (s.layers[0]) s.layers[0].animation.enter.preset = 'reveal-circle';
    });
    editor.undo();
    expect(editor.document?.slides[0]?.effects).toBeUndefined();
    editor.redo();
    expect(editor.document?.slides[0]?.effects?.lightSweep).toBe(true);
    editor.duplicateSlide(slide.id);
    expect(editor.document?.slides[1]?.effects).toEqual({ cinematic: true, lightSweep: true });
    expect(editor.document?.slides[1]?.layers[0]?.animation.enter.preset).toBe('reveal-circle');
    api.save.mockResolvedValue({ status: 'saved', version: 4 });
    await editor.save();
    expect(editor.saveState).toBe('saved');
    expect(validateDocument(editor.document).ok).toBe(true);
    editor.cancelAutosave();
  });

  it('a late response does not mark newer edits as saved', async () => {
    const editor = useEditorStore();
    const first = deferred<{ status: 'saved'; version: number }>();
    api.save
      .mockReturnValueOnce(first.promise)
      .mockResolvedValueOnce({ status: 'saved', version: 5 });
    editor.updateDocument((d) => (d.settings.loop = false));
    const saving = editor.save();
    editor.updateDocument((d) => (d.settings.showDots = false)); // edit while the request runs
    first.resolve({ status: 'saved', version: 4 });
    await saving;
    const key = localStorage.key(0);
    expect(JSON.parse(localStorage.getItem(key ?? '') ?? '{}')).toMatchObject({
      baseVersion: 4, document: { settings: { showDots: false } },
    });
    expect(editor.serverVersion).toBe(4);
    expect(editor.saveState).toBe('dirty');
    await editor.save();
    expect(api.save).toHaveBeenCalledTimes(2);
    expect(api.save.mock.calls[1]?.[3]).toBe(4); // expectedVersion of the second save
    expect(editor.saveState).toBe('saved');
    editor.cancelAutosave();
  });

  it('ignores a late acknowledgement after switching to another slider', async () => {
    const editor = useEditorStore();
    const first = deferred<{ status: 'saved'; version: number }>();
    api.save.mockReturnValueOnce(first.promise);
    editor.setTitle('First');
    const saving = editor.save();
    api.get.mockResolvedValueOnce({ id: 8, version: 1, title: 'Second', document: doc(), media: {} });
    await editor.load(8);
    editor.setTitle('Edited second');
    first.resolve({ status: 'saved', version: 4 });
    await saving;
    editor.finishEditing();
    expect(editor.serverVersion).toBe(1);
    expect(editor.dirty).toBe(true);
    const key = Object.keys(localStorage).find((k) => k.startsWith('sws-recovery:1:1:8:'));
    expect(JSON.parse(localStorage.getItem(key ?? '') ?? '{}')).toMatchObject({
      baseVersion: 1, title: 'Edited second',
    });
  });

  it('concurrent save calls are serialized', async () => {
    const editor = useEditorStore();
    const first = deferred<{ status: 'saved'; version: number }>();
    api.save.mockReturnValueOnce(first.promise);
    editor.updateDocument((d) => (d.settings.loop = false));
    const a = editor.save();
    const b = editor.save();
    first.resolve({ status: 'saved', version: 4 });
    await Promise.all([a, b]);
    expect(api.save).toHaveBeenCalledTimes(1);
    editor.cancelAutosave();
  });

  it('a conflict keeps local edits and blocks autosave', async () => {
    const editor = useEditorStore();
    api.save.mockResolvedValueOnce({ status: 'conflict', currentVersion: 9 });
    editor.updateDocument((d) => (d.settings.label = 'Mine'));
    await editor.save();
    expect(editor.saveState).toBe('conflict');
    expect(editor.conflictVersion).toBe(9);
    expect(editor.document?.settings.label).toBe('Mine');
    editor.updateDocument((d) => (d.settings.label = 'Mine 2'));
    await editor.save();
    expect(api.save).toHaveBeenCalledTimes(1);
  });

  it('invalid documents are not sent', async () => {
    const editor = useEditorStore();
    editor.updateDocument((d) => (d.settings.maxWidth = 1));
    await editor.save();
    expect(api.save).not.toHaveBeenCalled();
    expect(editor.saveState).toBe('invalid');
    editor.cancelAutosave();
  });

  it('a network failure keeps the edits and the expected version', async () => {
    const editor = useEditorStore();
    api.save.mockRejectedValueOnce(new Error('offline'));
    editor.updateDocument((d) => (d.settings.loop = false));
    await editor.save();
    expect(editor.saveState).toBe('error');
    expect(editor.serverVersion).toBe(3);
    expect(editor.document?.settings.loop).toBe(false);
    editor.cancelAutosave();
  });
  it('fits image width and height with aspect ratio, breakpoint overrides, and undo', () => {
    const editor = useEditorStore();
    editor.addLayer('image');
    const id = editor.selectedLayer?.id;
    if (!id) throw new Error('image');
    editor.updateLayer(id, (layer) => {
      if (layer.type === 'image') layer.content.attachmentId = 12;
    });
    editor.rememberMedia(12, { url: '/photo.jpg', width: 1600, height: 800 });
    const original = editor.selectedLayer?.layout;
    editor.fitImage(id, 'width');
    const fitted = editor.selectedLayer;
    if (!fitted || !editor.stage) throw new Error('layer');
    const box = layerBox(fitted, 'desktop', editor.stage.stageWidth, editor.stage.stageHeight);
    expect(box.left).toBe(0);
    expect(box.width).toBe(editor.stage.stageWidth);
    expect(box.width / box.height).toBeCloseTo(2);
    editor.undo();
    expect(editor.selectedLayer?.layout).toEqual(original);
    editor.device = 'mobile';
    editor.fitImage(id, 'height');
    const mobile = editor.selectedLayer;
    if (!mobile || !editor.stage) throw new Error('layer');
    const mobileBox = layerBox(mobile, 'mobile', editor.stage.stageWidth, editor.stage.stageHeight);
    expect(mobileBox.top).toBe(0);
    expect(mobileBox.height).toBe(editor.stage.stageHeight);
    expect(mobileBox.width / mobileBox.height).toBeCloseTo(2);
    expect(mobile.layout).toEqual(original);
    expect(validateDocument(editor.document).ok).toBe(true);
    editor.cancelAutosave();
  });

  it('does not resize locked images', () => {
    const editor = useEditorStore();
    editor.addLayer('image');
    const id = editor.selectedLayer?.id;
    if (!id) throw new Error('image');
    editor.updateLayer(id, (layer) => {
      layer.locked = true;
    });
    const before = editor.document;
    editor.fitImage(id, 'width');
    expect(editor.document).toBe(before);
    editor.cancelAutosave();
  });
});

describe('editor store layer tools', () => {
  beforeEach(async () => {
    setActivePinia(createPinia());
    window.localStorage.clear();
    api.get.mockResolvedValue({
      id: 7,
      title: 'T',
      status: 'unpublished',
      version: 3,
      modifiedGmt: '',
      publishedGmt: null,
      shortcode: '',
      document: doc(),
      media: {},
      published: null,
    });
    await useEditorStore().load(7);
  });

  it('copies, cuts and pastes layers with fresh ids and an offset', () => {
    const editor = useEditorStore();
    const first = editor.slide?.layers[0];
    if (!first) throw new Error('fixture layer');
    const before = editor.slide?.layers.length ?? 0;
    editor.selectLayer(first.id);
    editor.copyLayers();
    editor.pasteLayers();
    expect(editor.slide?.layers.length).toBe(before + 1);
    const pasted = editor.selectedLayers[0];
    expect(pasted?.id).not.toBe(first.id);
    expect(pasted?.layout.x).toBe(first.layout.x + 20);
    editor.cutLayers();
    expect(editor.slide?.layers.length).toBe(before);
    editor.pasteLayers();
    expect(editor.slide?.layers.length).toBe(before + 1);
    editor.clearSelection();
    editor.copyLayers(); // nothing selected keeps the clipboard
    expect(editor.clipboard.length).toBe(1);
    editor.selectAllLayers();
    expect(editor.selectedLayerIds.length).toBe(before + 1);
    editor.cancelAutosave();
  });

  it('aligns a single layer to the stage, several to their bounds, in one undo step', () => {
    const editor = useEditorStore();
    editor.addLayer('text');
    editor.addLayer('text');
    editor.selectAllLayers();
    const stage = editor.stage;
    if (!stage) throw new Error('stage');
    editor.alignSelected('left');
    const lefts = editor.selectedLayers.map(
      (l) => layerBox(l, 'desktop', stage.stageWidth, stage.stageHeight).left,
    );
    expect(new Set(lefts).size).toBe(1);
    editor.undo();
    editor.selectLayer(editor.selectedLayers[0]?.id ?? '');
    editor.alignSelected('center');
    const only = editor.selectedLayer;
    if (!only) throw new Error('selected');
    const box = layerBox(only, 'desktop', stage.stageWidth, stage.stageHeight);
    expect(box.left + box.width / 2).toBeCloseTo(stage.stageWidth / 2, 0);
    editor.distributeSelected('horizontal'); // fewer than three layers: no-op
    editor.cancelAutosave();
  });
});

describe('editor store structure and responsive tools', () => {
  beforeEach(async () => {
    setActivePinia(createPinia());
    window.localStorage.clear();
    api.get.mockResolvedValue({
      id: 7,
      title: 'T',
      status: 'unpublished',
      version: 3,
      modifiedGmt: '',
      publishedGmt: null,
      shortcode: '',
      document: doc(),
      media: {},
      published: null,
    });
    await useEditorStore().load(7);
  });

  it('adds, duplicates, reorders and removes slides', () => {
    const editor = useEditorStore();
    const first = editor.document?.slides[0];
    if (!first) throw new Error('slide');
    const initial = editor.document?.slides.length ?? 0;
    editor.addSlide();
    editor.duplicateSlide(first.id);
    const ids = editor.document?.slides.map((s) => s.id) ?? [];
    expect(ids.length).toBe(initial + 2);
    const copyId = ids[1] ?? '';
    expect(copyId).not.toBe(first.id);
    expect(editor.document?.slides[1]?.layers[0]?.id).not.toBe(first.layers[0]?.id);
    editor.moveSlide(copyId, 1);
    expect(editor.document?.slides[2]?.id).toBe(copyId);
    editor.removeSlide(copyId);
    expect(editor.document?.slides.length).toBe(initial + 1);
    editor.undo();
    expect(editor.document?.slides.length).toBe(initial + 2);
    editor.cancelAutosave();
  });

  it('reorders layers and resets a single breakpoint override', () => {
    const editor = useEditorStore();
    editor.addLayer('text');
    const top = editor.selectedLayers[0];
    if (!top) throw new Error('layer');
    const count = editor.slide?.layers.length ?? 0;
    editor.moveLayer(top.id, -1);
    expect(editor.slide?.layers[count - 2]?.id).toBe(top.id);
    editor.device = 'mobile';
    editor.setLayout(top.id, 'x', 123);
    expect(editor.slide?.layers.find((l) => l.id === top.id)?.overrides.mobile?.layout?.x).toBe(
      123,
    );
    editor.resetOverride(top.id, 'layout', 'x');
    expect(
      editor.slide?.layers.find((l) => l.id === top.id)?.overrides.mobile?.layout?.x,
    ).toBeUndefined();
    editor.cancelAutosave();
  });

  it('applies a preview width and jumps to a diagnostic', () => {
    const editor = useEditorStore();
    const bps = editor.document?.breakpoints;
    if (!bps) throw new Error('breakpoints');
    editor.setPreviewWidth(10); // clamped to 200 → mobile
    expect(editor.device).toBe('mobile');
    expect(editor.zoom).toBeCloseTo(200 / bps.mobile.stageWidth);
    editor.setPreviewWidth(Number.NaN); // ignored
    expect(editor.device).toBe('mobile');
    const layer = editor.slide?.layers[0];
    if (!layer) throw new Error('layer');
    editor.device = 'desktop';
    editor.focusDiagnostic({
      code: 'overflow',
      slideId: editor.document?.slides[0]?.id ?? '',
      layerId: layer.id,
      breakpoint: 'tablet',
    });
    expect(editor.device).toBe('tablet');
    expect(editor.selectedLayerIds).toEqual([layer.id]);
    editor.cancelAutosave();
  });
});

describe('editor store mixed edits', () => {
  beforeEach(async () => {
    setActivePinia(createPinia());
    window.localStorage.clear();
    api.get.mockResolvedValue({
      id: 7,
      title: 'T',
      status: 'unpublished',
      version: 3,
      modifiedGmt: '',
      publishedGmt: null,
      shortcode: '',
      document: doc(),
      media: {},
      published: null,
    });
    await useEditorStore().load(7);
  });

  it('undoes and redoes mixed layout, typography and device edits step by step', () => {
    const editor = useEditorStore();
    editor.addLayer('text');
    const id = editor.selectedLayers[0]?.id ?? '';
    const read = () => editor.slide?.layers.find((l) => l.id === id);
    editor.setLayout(id, 'x', 11); // desktop base
    editor.device = 'mobile';
    editor.setStyle(id, 'fontSize', 33); // mobile override
    editor.setLayout(id, 'x', 22); // mobile override
    editor.device = 'desktop';
    expect(read()?.layout.x).toBe(11);
    expect(read()?.overrides.mobile?.style?.fontSize).toBe(33);
    editor.undo();
    expect(read()?.overrides.mobile?.layout?.x).toBeUndefined();
    expect(read()?.overrides.mobile?.style?.fontSize).toBe(33);
    editor.undo();
    expect(read()?.overrides.mobile?.style?.fontSize).toBeUndefined();
    editor.undo();
    expect(read()?.layout.x).not.toBe(11);
    editor.redo();
    editor.redo();
    editor.redo();
    expect(read()?.layout.x).toBe(11);
    expect(read()?.overrides.mobile?.layout?.x).toBe(22);
    expect(read()?.overrides.mobile?.style?.fontSize).toBe(33);
    editor.cancelAutosave();
  });

  it('keeps zoom, device and preview width out of the document and its history', () => {
    const editor = useEditorStore();
    const before = editor.document;
    editor.zoom = 0.5;
    editor.device = 'tablet';
    editor.setPreviewWidth(500);
    expect(editor.document).toBe(before);
    expect(editor.canUndo).toBe(false);
    expect(editor.dirty).toBe(false);
  });

  it('renames, locks and hides layers per breakpoint without touching others', () => {
    const editor = useEditorStore();
    editor.addLayer('text');
    const id = editor.selectedLayers[0]?.id ?? '';
    const read = () => editor.slide?.layers.find((l) => l.id === id);
    editor.updateLayer(id, (l) => (l.name = 'Headline'));
    expect(read()?.name).toBe('Headline');
    editor.device = 'mobile';
    editor.setLayout(id, 'visible', false);
    expect(read()?.layout.visible).toBe(true);
    expect(read()?.overrides.mobile?.layout?.visible).toBe(false);
    editor.updateLayer(id, (l) => (l.locked = true));
    const box = read()?.layout.x;
    const changes = editor.previewTransforms(
      new Map([[id, { left: 400, top: 400, width: 50, height: 50 }]]), true,
    );
    expect(changes.size).toBe(0);
    editor.commitTransforms(changes);
    expect(read()?.layout.x).toBe(box);
    editor.cancelAutosave();
  });
});
