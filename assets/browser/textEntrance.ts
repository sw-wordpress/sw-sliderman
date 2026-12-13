import { enterKeyframes, phaseTiming } from '@shared/animation';
import type { ScheduledPhase } from '@shared/schedule';
import { isTextEntrance, type TextEntrance } from '@shared/types';

// Bound both DOM growth and concurrent Web Animations per headline.
const MAX_LETTERS = 160;
const active = new WeakMap<HTMLElement, () => void>();

function framesFor(preset: TextEntrance): Keyframe[] {
  const end = { opacity: 1, transform: 'none' };
  switch (preset) {
    case 'typewriter':
    case 'typewriter-natural':
      return [{ opacity: 0 }, { opacity: 1 }];
    case 'chars-fly':
      return [{ opacity: 0, transform: 'translateX(-1em) rotate(-75deg)' }, end];
    case 'chars-wave':
      return [
        { opacity: 0, transform: 'translateY(0.7em)' },
        { opacity: 1, transform: 'translateY(-0.15em)', offset: 0.65 },
        end,
      ];
    case 'chars-pop':
      return [
        { opacity: 0, transform: 'scale(0.2)' },
        { opacity: 1, transform: 'scale(1.15)', offset: 0.7 },
        end,
      ];
  }
}

// Repeatable rhythm so the same punctuation pauses occur in preview and on every replay.
function beats(letters: HTMLElement[], natural: boolean): number[] {
  let beat = 0;
  return letters.map((letter, index) => {
    const start = beat;
    beat += natural ? 0.65 + ((index * 17) % 11) / 15 : 1;
    if (natural && /[.,!?:;…]/u.test(letter.textContent ?? '')) beat += 1.5;
    return start;
  });
}

function splitText(text: HTMLElement, moving: boolean) {
  if (typeof Intl.Segmenter !== 'function' || (text.textContent?.length ?? 0) > MAX_LETTERS * 8)
    return null;
  const segmenter = new Intl.Segmenter(undefined, { granularity: 'grapheme' });
  const walker = document.createTreeWalker(text, NodeFilter.SHOW_TEXT);
  const parts: { original: Node; wrapper: HTMLElement }[] = [];
  const letters: HTMLElement[] = [];
  for (let original = walker.nextNode(); original; original = walker.nextNode()) {
    const wrapper = document.createElement('span');
    let word: HTMLElement | null = null;
    for (const { segment } of segmenter.segment(original.textContent ?? '')) {
      if (/^\s+$/u.test(segment)) {
        wrapper.append(segment);
        word = null;
        continue;
      }
      if (letters.length >= MAX_LETTERS) return null;
      // Keep words together despite the inline-block needed for individual transforms.
      if (moving && !word) {
        word = document.createElement('span');
        word.style.display = 'inline-block';
        word.style.maxWidth = '100%';
        wrapper.append(word);
      }
      const letter = document.createElement('span');
      if (moving) letter.style.display = 'inline-block';
      letter.textContent = segment;
      (word ?? wrapper).append(letter);
      letters.push(letter);
    }
    parts.push({ original, wrapper });
  }
  if (!letters.length) return null;
  for (const { original, wrapper } of parts) original.parentNode?.replaceChild(wrapper, original);
  function restore(): void {
    for (const { original, wrapper } of parts) wrapper.replaceWith(original);
  }
  return { letters, restore };
}

/** Both players own pause/cancel. Restore only our text nodes, retaining links and rich markup. */
export function playEntrance(el: HTMLElement, phase: ScheduledPhase, scale: number): Animation[] {
  active.get(el)?.();
  const { preset, durationMs, delayMs } = phase;
  const typing = preset === 'typewriter' || preset === 'typewriter-natural';
  const text = isTextEntrance(preset) ? el.querySelector<HTMLElement>('.sws-text') : null;
  const split = text && splitText(text, !typing);
  if (!split || !isTextEntrance(preset))
    return [el.animate(enterKeyframes(phase, scale), phaseTiming(phase, 'enter'))];

  const { letters, restore } = split;
  const starts = beats(letters, preset === 'typewriter-natural');
  const last = starts.at(-1) ?? 0;
  const duration = typing ? Math.min(1, durationMs) : durationMs * (last ? 0.4 : 1);
  const frames = framesFor(preset);
  const animations = letters.map((letter, index) =>
    letter.animate(frames, {
      delay: delayMs + (last ? ((starts[index] ?? 0) / last) * (durationMs - duration) : 0),
      duration,
      easing: typing ? 'steps(1, end)' : phase.easing,
      fill: 'backwards',
    }),
  );
  function cleanup(): void {
    if (active.get(el) !== cleanup) return;
    active.delete(el);
    restore();
  }
  active.set(el, cleanup);
  void Promise.all(animations.map((animation) => animation.finished)).then(cleanup, cleanup);
  return animations;
}
