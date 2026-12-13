import { afterEach, describe, expect, it, vi } from 'vitest';
import { TEXT_ENTRANCES, type TextEntrance } from '@shared/types';
import { playEntrance } from '../../assets/browser/textEntrance';

function play(el: HTMLElement, preset: TextEntrance) {
  return playEntrance(
    el,
    { preset, durationMs: 1000, delayMs: 250, easing: 'ease-out', distance: 0 },
    1,
  );
}

function setup(content: string) {
  const el = document.createElement('div');
  el.innerHTML = `<h2 class="sws-text">${content}</h2>`;
  const animate = vi.fn((_frames: Keyframe[], _options: KeyframeAnimationOptions) => {
    let resolve = () => {};
    let reject = (_error: Error) => {};
    const promise = new Promise<void>((done, fail) => {
      resolve = done;
      reject = fail;
    });
    return {
      finished: promise,
      finish: () => resolve(),
      cancel: () => reject(new Error('cancel')),
    };
  });
  Object.defineProperty(HTMLElement.prototype, 'animate', { configurable: true, value: animate });
  return { el, animate };
}

afterEach(() => {
  Reflect.deleteProperty(HTMLElement.prototype, 'animate');
});

describe('text entrances', () => {
  it.each(TEXT_ENTRANCES)('%s keeps graphemes, markup and phase boundaries', async (preset) => {
    const { el, animate } = setup('Ä <strong>👩‍💻</strong><br><a href="#x">Hi</a>');
    const before = el.innerHTML;
    const link = el.querySelector('a');
    const animations = play(el, preset);
    expect(animations).toHaveLength(4);
    expect(el.querySelector('a')).toBe(link);
    const timings = animate.mock.calls.map(([, options]) => options);
    expect(timings[0]).toMatchObject({ delay: 250, fill: 'backwards' });
    const last = timings.at(-1);
    expect(Number(last?.delay) + Number(last?.duration)).toBeCloseTo(1250);
    animations.forEach((a) => a.finish());
    await Promise.all(animations.map((a) => a.finished));
    expect(el.innerHTML).toBe(before);
    expect(el.querySelector('a')).toBe(link);
  });

  it('pauses longer after punctuation only for natural typing', () => {
    const { el, animate } = setup('A.BC');
    for (const preset of ['typewriter', 'typewriter-natural'] as const) {
      animate.mockClear();
      play(el, preset);
      const delay = (i: number) => Number(animate.mock.calls[i]?.[1].delay);
      const pause = delay(2) - delay(1);
      if (preset === 'typewriter') expect(pause).toBeCloseTo(delay(1) - delay(0));
      else expect(pause).toBeGreaterThan(delay(1) - delay(0));
    }
  });

  it('isolates replay from stale cancellation and restores the original node on abort', async () => {
    const { el } = setup('Hallo');
    const node = el.firstChild?.firstChild;
    play(el, 'chars-pop').forEach((a) => a.cancel());
    const next = play(el, 'chars-wave');
    await Promise.resolve();
    await Promise.resolve();
    expect(el.firstChild?.firstChild).not.toBe(node);
    next.forEach((a) => a.cancel());
    await Promise.allSettled(next.map((a) => a.finished));
    expect(el.firstChild?.firstChild).toBe(node);
  });

  it.each([' ', 'x'.repeat(161)])('falls back without changing empty or long text', (content) => {
    const { el, animate } = setup(content);
    const before = el.innerHTML;
    expect(play(el, 'chars-fly')).toHaveLength(1);
    expect(animate.mock.instances[0]).toBe(el);
    expect(el.innerHTML).toBe(before);
  });
});
