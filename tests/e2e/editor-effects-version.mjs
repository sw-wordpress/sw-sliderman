/** Built editor lazy-import regression; intercepted local files/API, no WordPress writes. */
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const root = fileURLToPath(new URL('../../', import.meta.url));
const cache = join(homedir(), '.cache/ms-playwright');
const chrome = readdirSync(cache).filter((name) => /^chromium-\d+$/.test(name)).sort().pop();
const browser = await chromium.launch({
  executablePath: [join(cache, chrome, 'chrome-linux/chrome'), join(cache, chrome, 'chrome-linux64/chrome')].find(existsSync),
  args: ['--no-sandbox'],
});
const document = JSON.parse(readFileSync(join(root, 'tests/fixtures/documents/valid/effects.json'), 'utf8'));
document.fontRefs = [];
for (const slide of document.slides) {
  slide.background.attachmentId = null;
  for (const layer of slide.layers) layer.style.fontRef = null;
}
const version = '1.2.3+review/test'; // Encoding must preserve the complete central version.
const config = {
  restRoot: 'http://sws.test/api/', nonce: 'test', locale: 'en_US', userId: 1, siteId: 1,
  version, adminUrl: '', capabilities: ['sws_edit_sliders', 'sws_publish_sliders'], fontsOffline: false,
};
const detail = {
  id: 7, title: 'Versioned effects', status: 'unpublished', version: 1, modifiedGmt: '',
  publishedGmt: null, shortcode: '', document, media: {}, published: null, previewUrl: '',
};
const effectDocument = JSON.parse(readFileSync(join(root, 'tests/fixtures/documents/valid/effect.json'), 'utf8'));
effectDocument.fontRefs = [];
for (const slide of effectDocument.slides) {
  slide.background.attachmentId = null;
  for (const layer of slide.layers) {
    layer.style.fontRef = null;
    if (layer.type === 'effect') {
      Object.assign(layer.content, { schemaVersion: 1, params: { count: 500 }, fallbackImageId: null, assets: {} });
    }
  }
}
const particle = JSON.parse(readFileSync(join(root, 'schemas/effects/particle-field.json'), 'utf8'));
config.effects = [{
  type: particle.type, label: particle.label, description: particle.description, category: particle.category,
  continuous: particle.continuous, schemaVersion: particle.schemaVersion, schema: particle.schema,
  presets: particle.presets, assets: particle.assets, module: '/build/gpu/particle-field.js?ver=1', builtin: true,
}];
const page = await browser.newPage({ viewport: { width: 1400, height: 1000 } });
const requests = [];
const errors = [];
page.on('request', (request) => requests.push(request.url()));
page.on('pageerror', (error) => errors.push(error.message));
await page.route('**/*', async (route) => {
  const url = new URL(route.request().url());
  assert.equal(url.origin, 'http://sws.test');
  if (url.pathname.startsWith('/build/')) {
    return route.fulfill({
      body: readFileSync(join(root, url.pathname.slice(1))),
      contentType: url.pathname.endsWith('.js') ? 'text/javascript' : url.pathname.endsWith('.css') ? 'text/css' : 'font/woff2',
    });
  }
  if (url.pathname.startsWith('/api/')) {
    const body = url.pathname === '/api/sliders/7' ? detail : url.pathname === '/api/sliders/8' ? { ...detail, id: 8, document: effectDocument } : [];
    return route.fulfill({ contentType: 'application/json', body: JSON.stringify(body) });
  }
  return route.fulfill({ contentType: 'text/html', body: `<!doctype html><link rel="stylesheet" href="/build/editor/editor.css"><link rel="stylesheet" href="/build/runtime/runtime.css"><div class="wrap sws-wrap"><div id="sw-sliderman-app"></div></div><p class="sws-admin-footer">Author line</p><script>window.swsEditorConfig=${JSON.stringify(config)}</script><script type="module" src="/build/editor/editor.js?ver=${encodeURIComponent(version)}"></script>` });
});
try {
  await page.goto('http://sws.test/#/sliders/7');
  await page.locator('.sws-canvas__frame').waitFor();
  assert.equal(await page.locator('.sws-admin-footer').isVisible(), false, 'no author line in the full-height editor');
  const editorHeight = await page.locator('.sws-shell--editor').evaluate((el) => el.getBoundingClientRect().height);
  assert.equal(editorHeight, 968, 'the editor keeps the complete viewport below the admin bar');
  assert.equal(requests.filter((url) => url.includes('/heroEffects-')).length, 0, 'effect module stays lazy');
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  await page.locator('.sws-light-sweep').waitFor();
  const effectRequests = requests.filter((url) => url.includes('/heroEffects-'));
  assert.equal(effectRequests.length, 1, 'one lazy module request, no unversioned preload');
  assert.equal(new URL(effectRequests[0]).searchParams.get('ver'), version);
  assert.deepEqual(errors, []);
  // The lazy GPU preview chunk is versioned as well (it is only requested for effect layers).
  assert.equal(requests.filter((url) => /\/preview-[\w-]+\.js/.test(url)).length, 0, 'GPU preview stays lazy');
  await page.goto('http://sws.test/#/sliders/8');
  await page.locator('.sws-canvas__frame').waitFor();
  await page.locator('.sws-fx').first().waitFor();
  await page.waitForTimeout(1500);
  const previewRequests = requests.filter((url) => /\/preview-[\w-]+\.js/.test(url));
  assert.ok(previewRequests.length >= 1, 'the GPU preview chunk is requested for an effect layer');
  for (const url of previewRequests) assert.equal(new URL(url).searchParams.get('ver'), version, url);
  for (const width of [1400, 375]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.goto('http://sws.test/#/');
    await page.locator('.sws-list').waitFor();
    assert.equal(await page.locator('.sws-admin-footer').isVisible(), true, 'author line is visible in the overview');
    await page.goto('http://sws.test/#/fonts');
    await page.locator('.sws-list').waitFor({ state: 'detached' });
    assert.equal(await page.locator('.sws-admin-footer').isVisible(), false, 'author line is limited to the overview');
    await page.goto('http://sws.test/#/sliders/7');
    await page.locator('.sws-canvas__frame').waitFor();
    assert.equal(await page.locator('.sws-admin-footer').isVisible(), false, 'author line stays hidden after opening an editor');
  }
  console.log('✓ author line: overview only on desktop and mobile; full-height editor unchanged');
  console.log('✓ built editor: effects stay lazy and load once with the encoded central plugin version');

  await page.setViewportSize({ width: 1400, height: 1000 });
  const staticSlide = await page.locator('.sws-canvas__frame .sws-slide').evaluate((slide) => slide.outerHTML);
  const runtimeConfig = {
    ...document.settings, breakpoints: document.breakpoints, slides: [document.slides[0]],
  };
  const frontend = await browser.newPage();
  try {
    await frontend.setContent(
      '<section class="sws-slider" data-sws-slider><div class="sws-viewport">' + staticSlide +
      '</div><script class="sws-config" type="application/json">' + JSON.stringify(runtimeConfig) +
      '</script></section>',
    );
    await frontend.addStyleTag({ content: readFileSync(join(root, 'build/runtime/runtime.css'), 'utf8') });
    await frontend.addScriptTag({ content: readFileSync(join(root, 'build/runtime/effects.js'), 'utf8') });
    await frontend.addScriptTag({ content: readFileSync(join(root, 'build/runtime/runtime.js'), 'utf8') });
    await frontend.waitForFunction(() => document.querySelector('.sws-light-sweep'));
    await frontend.evaluate(() => {
      window.timelineReference = document.querySelector('.sws-slide').getAnimations({ subtree: true });
      for (const animation of window.timelineReference) animation.pause();
    });
    await page.getByRole('button', { name: 'Timeline', exact: true }).click();
    const panel = page.getByRole('region', { name: 'Timeline', exact: true });
    const playhead = panel.getByRole('slider', { name: 'Playhead' });
    const readFrame = (stage) => {
      const cta = getComputedStyle(stage.querySelector('[data-sws-layer="cta"] .sws-layer__anim'));
      const heading = getComputedStyle(stage.querySelector('[data-sws-layer="headline"] .sws-layer__anim'));
      return [cta.opacity, cta.clipPath, heading.clipPath, getComputedStyle(stage).transform];
    };
    let original;
    for (const time of [250, 1100, 5400, 250]) {
      await playhead.fill(String(time));
      await page.locator('.sws-light-sweep').waitFor();
      await frontend.evaluate((ms) => {
        for (const animation of window.timelineReference) animation.currentTime = ms;
      }, time);
      const expected = await frontend.locator('.sws-stage').evaluate(readFrame);
      const actual = await page.locator('.sws-canvas__frame .sws-stage').evaluate(readFrame);
      assert.deepEqual(actual, expected, 'editor scrub matches frontend at ' + time + ' ms');
      if (time === 250) {
        if (original) assert.deepEqual(actual, original, 'seeking backwards restores the same frame');
        original = actual;
      }
    }
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.waitForFunction(() => document.querySelector('button[aria-label="Play timeline"]').disabled);
    await playhead.press('ArrowRight');
    assert.equal(await playhead.inputValue(), '300', 'manual seeking is still available with reduced motion');
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await panel.getByRole('button', { name: 'Play timeline' }).click();
    await page.waitForFunction(() => Number(document.querySelector('.sws-timeline input[type=range]').value) > 350);
    await panel.getByRole('button', { name: 'Pause timeline' }).click();
    await panel.getByRole('button', { name: 'Return to editing' }).click();
    assert.equal(await page.locator('.sws-light-sweep').count(), 0, 'ending scrubbing cleans up effects');
    assert.equal(await playhead.inputValue(), '0');

    const entrance = panel.getByRole('button', { name: 'Button · Entrance' });
    const move = await entrance.boundingBox();
    await page.mouse.move(move.x + 12, move.y + 10);
    await page.mouse.down();
    await page.mouse.move(move.x + 92, move.y + 10, { steps: 6 });
    await page.mouse.up();
    assert.equal(await panel.getByLabel('Start (ms)').inputValue(), '1300');
    const resize = await entrance.locator('..').locator('.sws-timeline__resize').boundingBox();
    await page.mouse.move(resize.x + 3, resize.y + 10);
    await page.mouse.down();
    await page.mouse.move(resize.x + 43, resize.y + 10, { steps: 6 });
    await page.mouse.up();
    assert.equal(await panel.getByLabel('Duration (ms)').inputValue(), '1100');
    await page.keyboard.press('Control+z');
    assert.equal(await panel.getByLabel('Duration (ms)').inputValue(), '600');
    await page.keyboard.press('Control+z');
    assert.equal(await panel.getByLabel('Start (ms)').inputValue(), '300');

    await page.setViewportSize({ width: 375, height: 1000 });
    await panel.getByLabel('Timeline zoom').selectOption('4');
    const overflow = await panel.locator('.sws-timeline__scroll').evaluate((el) => ({
      scrollWidth: el.scrollWidth, width: el.clientWidth, page: document.documentElement.clientWidth,
    }));
    assert.ok(overflow.scrollWidth > overflow.width && overflow.width <= overflow.page, 'the enlarged timeline scrolls within the phone viewport');
    assert.deepEqual(errors, []);
    console.log('✓ timeline: frontend parity, backwards seeking, reduced motion, drag, resize, undo and mobile overflow');
  } finally {
    await frontend.close();
  }
} finally {
  await browser.close();
}
