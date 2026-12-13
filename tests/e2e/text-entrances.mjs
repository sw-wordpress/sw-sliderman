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
            enter: { preset, startMs: 2000, durationMs: 3000, easing: 'linear', distance: 0 },
            exit: { mode: 'slide-end' },
          },
        },
      ],
    }),
  ),
};
const content = 'Hi, <strong>Ä👩‍💻</strong><br><a href="#link">OK</a>';
try {
  await page.setContent(`<section class="sws-slider" data-sws-slider>
    <div class="sws-viewport">${config.slides
      .map(
        (
          { id },
          index,
        ) => `<div class="sws-slide ${index ? '' : 'sws-is-active'}" ${index ? 'hidden inert' : ''}>
      <div class="sws-stage" style="height:300px"><div class="sws-layer" data-sws-layer="${id}">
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
    await page.locator('.sws-next').click();
  }
  await page.waitForSelector('.sws-text a span', { state: 'attached', timeout: 3000 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.waitForSelector('.sws-text a span', { state: 'detached', timeout: 3000 });
  assert.equal(await page.locator('.sws-is-active .sws-text').innerHTML(), content);
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
