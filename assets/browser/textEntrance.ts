import { enterKeyframes, phaseTiming } from '@shared/animation';
import type { ScheduledPhase } from '@shared/schedule';
import { isTextEntrance, type TextEntrance } from '@shared/types';

// Bound both DOM growth and concurrent Web Animations per headline.
const MAX_LETTERS = 160;

// Isolated glyphs lose their contextual forms even at the correct coordinates.
const JOINED_SCRIPT =
  /[\p{Script=Arabic}\p{Script=Syriac}\p{Script=Mongolian}\p{Script=Nko}\p{Script=Adlam}\p{Script=Mandaic}\p{Script=Manichaean}\p{Script=Phags_Pa}\p{Script=Psalter_Pahlavi}\p{Script=Hanifi_Rohingya}\p{Script=Sogdian}]/u;
const active = new WeakMap<HTMLElement, () => void>();

type Offset = { x: number; y: number };

function flight(
  phase: ScheduledPhase,
  rect: DOMRect,
  local: (x: number, y: number) => Offset,
): Keyframe[] {
  const edge = phase.flyFrom ?? 'left';
  const horizontal = edge === 'left' || edge === 'right';
  const sign = edge === 'left' || edge === 'top' ? -1 : 1;
  const margin = Math.max(rect.width, rect.height);
  const distance = {
    left: rect.right,
    right: window.innerWidth - rect.left,
    top: rect.bottom,
    bottom: window.innerHeight - rect.top,
  }[edge];
  const move = (amount: number) => {
    const { x, y } = local(horizontal ? sign * amount : 0, horizontal ? 0 : sign * amount);
    return `translate(${x}px, ${y}px)`;
  };
  const frames: Keyframe[] = [
    { opacity: 0, transform: `${move(distance + margin)} rotate(${sign * 90}deg)` },
    { opacity: 1, offset: 0.12 },
  ];
  if (phase.bounce) {
    const overshoot = Math.min(8, margin * 0.15);
    frames.push(
      { transform: move(-overshoot), offset: 0.76 },
      { transform: move(overshoot * 0.3), offset: 0.9 },
    );
  }
  return [...frames, { opacity: 1, transform: 'none' }];
}

function framesFor(
  preset: TextEntrance,
  phase: ScheduledPhase,
  rect: DOMRect,
  local: (x: number, y: number) => Offset,
): Keyframe[] {
  const end = { opacity: 1, transform: 'none' };
  switch (preset) {
    case 'typewriter':
    case 'typewriter-natural':
      return [{ opacity: 0 }, { opacity: 1 }];
    case 'chars-fly':
      return flight(phase, rect, local);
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
  const content = text.textContent ?? '';
  if (typeof Intl.Segmenter !== 'function' || content.length > MAX_LETTERS * 8) return null;
  if (moving && JOINED_SCRIPT.test(content)) return null;
  const segmenter = new Intl.Segmenter(undefined, { granularity: 'grapheme' });
  const walker = document.createTreeWalker(text, NodeFilter.SHOW_TEXT);
  const parts: { original: Node; wrapper: HTMLElement }[] = [];
  const letters: HTMLElement[] = [];
  const ranges: Range[] = [];
  for (let original = walker.nextNode(); original; original = walker.nextNode()) {
    const wrapper = document.createElement('span');
    // Keep the entire run in flow so kerning and wrapping survive the animation.
    const node = moving ? original.cloneNode() : null;
    if (node) {
      wrapper.style.position = 'relative';
      const source = document.createElement('span');
      source.style.opacity = '0';
      source.append(node);
      wrapper.append(source);
    }
    for (const { segment, index } of segmenter.segment(original.textContent ?? '')) {
      if (/^\s+$/u.test(segment)) {
        if (!moving) wrapper.append(segment);
        continue;
      }
      if (letters.length >= MAX_LETTERS) return null;
      const letter = document.createElement('span');
      if (node) {
        const range = document.createRange();
        range.setStart(node, index);
        range.setEnd(node, index + segment.length);
        ranges.push(range);
        letter.setAttribute('aria-hidden', 'true');
        letter.style.cssText = 'position:absolute;left:0;top:0;white-space:pre;pointer-events:none';
      }
      letter.textContent = segment;
      wrapper.append(letter);
      letters.push(letter);
    }
    parts.push({ original, wrapper });
  }
  if (!letters.length) return null;
  for (const { original, wrapper } of parts) original.parentNode?.replaceChild(wrapper, original);
  const body = text.closest<HTMLElement>('.sws-layer__body');
  const overflow = body?.style.overflow;
  if (body && moving) body.style.overflow = 'visible';
  const transform = body && getComputedStyle(body).transform;
  const inverse = transform && transform !== 'none' ? new DOMMatrix(transform).inverse() : null;
  const local = (x: number, y: number) => inverse?.transformPoint({ x, y }) ?? { x, y };
  // Measure both text baselines before writing any offsets. Range excludes line-height leading.
  const positions = ranges.map((range, i) => {
    const letter = letters[i];
    if (!letter) return null;
    const target = range.getBoundingClientRect();
    const copy = document.createRange();
    copy.selectNodeContents(letter);
    const origin = copy.getBoundingClientRect();
    return { target, ...local(target.left - origin.left, target.top - origin.top) };
  });
  positions.forEach((position, i) => {
    const letter = letters[i];
    if (!position || !letter) return;
    letter.style.left = `${position.x}px`;
    letter.style.top = `${position.y}px`;
  });
  function restore(): void {
    if (body && moving) body.style.overflow = overflow ?? '';
    for (const { original, wrapper } of parts) wrapper.replaceWith(original);
  }
  function metricsChanged(): boolean {
    return ranges.some((range, i) => {
      const before = positions[i]?.target;
      const after = range.getBoundingClientRect();
      return before && (before.width !== after.width || before.height !== after.height);
    });
  }
  return { letters, restore, positions, local, metricsChanged };
}

/** Both players own pause/cancel. Restore only our text nodes, retaining links and rich markup. */
export function playEntrance(
  el: HTMLElement,
  phase: ScheduledPhase,
  scale: number,
  scrub?: AbortSignal,
): Animation[] {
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

  const animations = letters.map((letter, index) =>
    letter.animate(
      framesFor(preset, phase, split.positions[index]?.target ?? new DOMRect(), split.local),
      {
        delay: delayMs + (last ? ((starts[index] ?? 0) / last) * (durationMs - duration) : 0),
        duration,
        easing: typing ? 'steps(1, end)' : phase.easing,
        fill: 'backwards',
      },
    ),
  );
  // Responsive CSS can change both the font size and line breaks during the start delay.
  // Restore normal flow before the next paint instead of showing stale pixel positions.
  const container = text?.closest('.sws-slider');
  let observer: ResizeObserver | undefined;
  if (!typing && container && typeof ResizeObserver !== 'undefined') {
    const width = getComputedStyle(container).width;
    observer = new ResizeObserver(() => {
      if (active.get(el) !== cleanup || getComputedStyle(container).width === width) return;
      stop();
    });
    observer.observe(container);
  }
  function stop(): void {
    cleanup();
    animations.forEach((animation) => animation.cancel());
  }
  function fontsLoaded(): void {
    if (split && split.metricsChanged()) stop();
  }
  if (!typing) document.fonts?.addEventListener?.('loadingdone', fontsLoaded);
  function cleanup(): void {
    if (active.get(el) !== cleanup) return;
    observer?.disconnect();
    document.fonts?.removeEventListener?.('loadingdone', fontsLoaded);
    scrub?.removeEventListener('abort', cleanup);
    active.delete(el);
    restore();
  }
  active.set(el, cleanup);
  // The playhead can seek backwards after all characters have reached their end time.
  if (scrub) scrub.addEventListener('abort', cleanup, { once: true });
  else void Promise.all(animations.map((animation) => animation.finished)).then(cleanup, cleanup);
  return animations;
}
