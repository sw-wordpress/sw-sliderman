/** Run after npm run build with Playwright Chromium or CHROMIUM_PATH. */
import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
const page = await browser.newPage();
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));
const config = {
  autoplay: false,
  loop: true,
  breakpoints: Object.fromEntries(
    ['desktop', 'tablet', 'mobile'].map((name) => [
      name,
      { minWidth: 0, stageWidth: 800, stageHeight: 300 },
    ]),
  ),
  slides: ['typewriter', 'typewriter-natural', 'chars-fly', 'chars-wave', 'chars-pop'].map(
    (preset) => ({
      id: preset,
      durationMs: 6000,
      transition: { type: 'fade', durationMs: 150 },
      layers: [
        {
          id: preset,
          animation: {
            enter: {
              ...(preset === 'chars-fly' ? { flyFrom: 'right', bounce: true } : {}),
              preset,
              startMs: 2000,
              durationMs: 3000,
              easing: 'linear',
              distance: 0,
            },
            exit: { mode: 'slide-end' },
          },
        },
      ],
    }),
  ),
};
const content = 'AV, <strong>Ä👩‍💻</strong><br><a href="#link">OK</a>';
try {
  await page.setContent(`<section class="sws-slider" data-sws-slider>
    <div class="sws-viewport">${config.slides
      .map(
        (
          { id },
          index,
        ) => `<div class="sws-slide ${index ? '' : 'sws-is-active'}" ${index ? 'hidden inert' : ''}>
      <div class="sws-stage" style="height:300px"><div class="sws-layer" style="left:200px;top:80px;width:300px;font:42px serif;letter-spacing:2px" data-sws-layer="${id}">
      <div class="sws-layer__anim"><div class="sws-layer__body"><h2 class="sws-text">${content}</h2></div></div></div></div></div>`,
      )
      .join('')}</div>
    <div class="sws-controls"><button class="sws-next">Next</button></div>
    <script type="application/json" class="sws-config">${JSON.stringify(config)}</script></section>`);
  await page.addStyleTag({ path: 'build/runtime/runtime.css' });
  await page.addScriptTag({ path: 'build/runtime/runtime.js' });
  for (const { id } of config.slides) {
    const selector = `.sws-is-active [data-sws-layer="${id}"] .sws-text`;
    await page.waitForFunction(
      (sel) =>
        document
          .querySelector(sel)
          ?.getAnimations({ subtree: true })
          .some((a) => a.playState === 'running'),
      selector,
      { timeout: 4000 },
    );
    const text = page.locator(selector);
    let positions;
    if (id.startsWith('chars-')) {
      const result = await text.evaluate((el) => {
        const [first, second] = el.getAnimations({ subtree: true });
        first.pause();
        first.currentTime = 2000;
        const start = first.effect.target.getBoundingClientRect().left;
        first.currentTime = 2000 + 1200 * 0.76;
        const bounce = first.effect.target.getBoundingClientRect().left;
        first.currentTime = first.effect.getComputedTiming().endTime - 0.01;
        second.pause();
        second.currentTime = second.effect.getComputedTiming().endTime - 0.01;
        const position = (node) => {
          const range = document.createRange();
          range.selectNodeContents(node);
          const rect = range.getBoundingClientRect();
          return [rect.left, rect.top];
        };
        const measurement = {
          outside: start >= window.innerWidth,
          overshoot: first.effect.target.getBoundingClientRect().left - bounce,
          positions: [first, second].map((a) => position(a.effect.target)),
          overflow: getComputedStyle(el.parentElement).overflow,
        };
        first.currentTime = second.currentTime = 2000;
        return measurement;
      });
      if (id === 'chars-fly') {
        assert.equal(result.outside, true);
        assert.equal(result.overflow, 'visible');
        assert.ok(result.overshoot > 0 && result.overshoot <= 8);
      }
      positions = result.positions;
    }
    const states = await text.evaluate((el) => {
      const animations = el.getAnimations({ subtree: true });
      return animations.map((animation) => {
        animation.pause();
        animation.currentTime = 3450;
        const opacity = getComputedStyle(animation.effect.target).opacity;
        animation.finish();
        return opacity;
      });
    });
    assert.equal(states.length, 7);
    assert.equal(states[0], '1');
    assert.equal(states.at(-1), '0');
    await text.locator('a span').first().waitFor({ state: 'detached', timeout: 2000 });
    assert.equal(await text.innerHTML(), content);
    if (positions) {
      const expected = await text.evaluate((el) => {
        const node = el.firstChild;
        return [0, 1].map((index) => {
          const range = document.createRange();
          range.setStart(node, index);
          range.setEnd(node, index + 1);
          const rect = range.getBoundingClientRect();
          return [rect.left, rect.top];
        });
      });
      positions.flat().forEach((value, i) => assert.ok(Math.abs(value - expected.flat()[i]) < 0.1));
    }
    await page.locator('.sws-next').click();
  }
  await page.waitForSelector('.sws-text a span', { state: 'attached', timeout: 3000 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.waitForSelector('.sws-text a span', { state: 'detached', timeout: 3000 });
  assert.equal(await page.locator('.sws-is-active .sws-text').innerHTML(), content);
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  for (const [index, id] of [
    'typewriter-natural',
    'chars-fly',
    'chars-wave',
    'chars-pop',
  ].entries()) {
    await page.locator('.sws-next').click();
    const text = page.locator(`.sws-is-active [data-sws-layer="${id}"] .sws-text`);
    await text.locator('a span').first().waitFor({ state: 'attached' });
    if (!index) continue;
    await page.waitForFunction(() =>
      document
        .querySelector('.sws-is-active .sws-text')
        ?.getAnimations({ subtree: true })
        .some((animation) => animation.playState === 'running'),
    );
    if (id === 'chars-wave') {
      await text.evaluate((el) => {
        document.fonts.dispatchEvent(new Event('loadingdone'));
        if (!el.querySelector('a span')) throw new Error('Unrelated font stopped playback');
        el.style.fontFamily = 'monospace';
        document.fonts.dispatchEvent(new Event('loadingdone'));
      });
    } else
      await page.locator('.sws-slider').evaluate(
        (el, width) => {
          el.style.width = `${width}px`;
        },
        850 - index * 100,
      );
    await text.locator('a span').first().waitFor({ state: 'detached', timeout: 1000 });
    assert.equal(await text.innerHTML(), content);
    assert.equal(
      await text.evaluate((el) => getComputedStyle(el.parentElement).overflow),
      'hidden',
    );
  }
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
