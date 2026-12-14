# Performance findings and roadmap

Review baseline `09e7aa0`, 14 December 2026. Preserve server-rendered slides, published CSS artifacts, local fonts, the standalone runtime and optional GPU modules. See [PLAN §11](../PLAN.md#11-frontend-ausgabe-und-performance) for product constraints.

## Measurements before phase 1

The existing build passed `node bin/check-bundles.mjs`.

| Asset | KiB gzip | Enforced budget in KiB |
| --- | ---: | ---: |
| Runtime JS including optional effects | 7.56 | 60 |
| Runtime CSS | 1.34 | 25 |
| GPU platform | 9.13 | 30 |
| Particle field | 14.36 | 25 |

The editor build contained approximately 304 KiB CSS, 256 KiB entry JS, 176 KiB editor view JS, 348 KiB lazy rich-text JS and a 172 KiB icon font, uncompressed. These are file sizes. Route-specific transfer and execution costs still need browser measurements.

### Document processing

Node 22.22.3, median milliseconds over 50 iterations after 10 warmups. Generate 1, 10 or 30 slides with 10 uniquely identified copies of the first layer of [basic.json](../tests/fixtures/documents/valid/basic.json) per slide. Change the x coordinate, using `produce`, `collectIssues` and recovery-style JSON serialization. Repeat for five selected layers or update all five in one pass.

| Layers | One update | Five separate updates | Five in one pass |
| ---: | ---: | ---: | ---: |
| 10 | 1.0 | 5.0 | 0.9 |
| 100 | 8.8 | 44.5 | 7.5 |
| 300 | 25.5 | 106.4 | 19.9 |

The batched experiment reduced processing time by roughly 80%. All three columns describe the original code paths or a simulation of batching. They exclude Vue, layout, paint and storage I/O. A 60 Hz frame allows about 16.7 ms for all work, so even one full pass per frame is expensive on large documents.

### Phase 1 comparison

Separate Node benchmark with the Pinia store from the baseline and the revised store, using the same fixture sizes. For each of 60 movements of five layers, call the original `moveLayerBox` five times in a gesture or call `previewTransforms` once with five boxes. Discard ten warmups for timing. Mock the API and count storage calls. Run separately from the tests.

| Layers | Original median ms per move | Preview median ms per move |
| --- | ---: | ---: |
| 10 | 9.71 | 0.14 |
| 100 | 64.20 | 0.15 |
| 300 | 132.56 | 0.15 |

For each size, storage calls during 60 movements fell from 300 to zero. This comparison includes store actions, excludes browser rendering, actual storage I/O and release-time work, and measures no FPS. The final update and deferred validation still cost time. Prefer operation counts over machine-specific timing thresholds in CI.

## Delivery plan

For each change, first add a regression case and run it against the current implementation. Repeat the same test and measurement after the change, then run the full project checks and coverage. Keep the same fixtures, browser, device and throttling for comparisons. Estimates include tests and are provisional.

| Phase | Scope | Initial estimate | Status |
| --- | --- | --- | --- |
| 1 | Editor interactions, validation and recovery | 2–3 days | Implemented, practical acceptance open |
| 2 | PHP and database work | 1–2 days | Implemented, practical acceptance open |
| 3 | Responsive images and load priority | 1–2 days | Proposed |
| 4 | Editor memory and startup | 2–4 days | Proposed |

### 1. Editor interactions · P0 · very high impact

Previously every moved layer triggered a full clone, validation, serialization, synchronous storage write and autosave rescheduling per pointer event. History already grouped undo steps.

- [Canvas](../assets/editor/features/editor/StageCanvas.vue) keeps transient positions, sizes and rotations, processes the latest movement per animation frame and reuses unchanged layer styles. Release processes any pending movement and commits once. Escape, cancellation and lost capture discard the preview.
- [Store](../assets/editor/stores/editor.ts) copies affected layers and shares unchanged layers and slides. Keyboard movement, alignment and distribution also commit once. The existing timeline already previews locally.
- Field feedback stays local. Full validation follows 250 ms of inactivity, local recovery 400 ms and server autosave 3 s. Saving validates immediately and flushes pending recovery. Hiding or leaving the editor flushes pending recovery. Successful saves clear the matching copy. Late replies must preserve newer changes and respect slider switches.
- Recovery is best effort. A crash before the timer fires can lose the last 400 ms of committed edits. An uncommitted pointer preview is transient.

**Before and after** — [UI tests](../tests/unit/editor-ui.test.ts) and [store tests](../tests/unit/editor-store.test.ts) reproduce document replacement during drag, three changes for a three-layer alignment, immediate validation and a late save overwriting another slider's version. The revised expectations are zero draft changes during preview, one per completed gesture or alignment, delayed checks, and independent recovery per slider. The 10/100/300-layer cases check reference reuse and undo. Run `npm test -- tests/unit/editor-ui.test.ts tests/unit/editor-store.test.ts`.

### 2. PHP and database work · P1 · high impact

[WordPress integration tests](../tests/wp/tests/BlockTest.php) compare the baseline `405e2de` with phase 2 on private MariaDB. Counts cover the indicated calls with cold caches. They do not measure elapsed time or all queries on a WordPress page.

| Operation | Before | After |
| --- | ---: | ---: |
| Published snapshot reads for head preparation and two instances of one slider | 3 | 1 |
| Repository queries for two matching sliders | 6 | 3 |
| Repository queries for ten matching sliders | 14 | 3 |

[PublishedSliders](../src/Rendering/PublishedSliders.php) shares validated, enabled slides by site and slider within a request. Post and metadata changes invalidate entries. A missing style registration triggers an artifact recheck. Private previews validate once outside the public cache. Instance IDs and permission-dependent diagnostics are generated per render. Asset preparation reuses registered handles. Object-shaped effect parameters are decoded only for supported effects.

[Slider lists](../src/Infrastructure/WpSliderRepository.php) use WordPress for ordered IDs and totals, then one batch for summaries. MySQL 5.7.8+ and MariaDB 10.2.7+ return compact publication fields after checking the document hash. Older servers return snapshots for PHP verification in the same batch. The compatibility path was exercised with a simulated older server version. REST may additionally prime full posts in one batch for WordPress object permissions. The7 needs only the summaries.

**Acceptance** — Insert one published slider twice. Confirm independent controls and stable styles. Save a draft, check preview and live output, publish and reload. Verify list status, search, trash, restore and the The7 selector where installed.

### 3. Image delivery · P1 · high impact

Each instance can currently mark a starting image high priority. Backgrounds use 100vw, and layers use 100vw on mobile and base width elsewhere. Boxed or narrow layers can download oversized candidates.

- Evaluate automatic page-level hero selection plus explicit hero and below-the-fold modes. Keep visible hero images eager, later slides lazy and dimensions reserved. Coordinate priority with the theme.
- Derive sizes from the shared layout, breakpoints, layer overrides and slider width constraints. Compare selected candidates and bytes on mobile, desktop and boxed layouts.
- Trial a responsive hero preload only for a known hero. Match image candidates and sizes exactly. Check duplicate requests, LCP and slider layout shift before enabling it.

### 4. Editor memory and startup · P1–P2

History holds up to 100 states. Full copies of a 300 KB document represent about 30 MB of serialized content before object overhead. Extend phase 1 sharing to other edits, copying only changed paths. Verify undo, redo branching, heap retention and garbage collection over 100 edits.

Measure list and editor startup separately. Evaluate loading WordPress media on demand, a smaller SVG icon set, route-specific CSS and lazy dialogs, advanced panels and font tools. Preserve the existing rich-text split and versioned assets.

### Additional frontend experiments · P2

- [Runtime boot](../assets/runtime/index.ts) initializes every instance. Trial near-viewport initialization with IntersectionObserver, an eager hero, keyboard/focus and direct-navigation fallback. Preserve no-JS output and existing playback visibility handling.
- A 30 × 10 slider emits about 900 layer wrappers before content and controls. Profile HTML, DOM and layout costs before trying inert templates for later slides and mounting adjacent slides ahead of navigation. Check accessibility, transitions, navigation and no-JS behavior. This is the highest-effort experiment.

## Regression targets and open evidence

| Check | Target |
| --- | --- |
| Standard JS / CSS | Aim for ≤15 / ≤5 KiB gzip within existing budgets |
| Continuous canvas movement | Zero full-document passes or recovery writes attributable to movement |
| Completed gesture | One document commit and undo step |
| Browser interaction | Target 60 FPS on a recorded reference device |
| Published snapshot reads | One per distinct slider per request |
| List query count | Independent of page size |
| Slider-induced layout shift | Zero |

Use Vitest for operation counts, PHPUnit for SQL counts, and Playwright traces for frame times, long tasks, network requests and layout shifts. Record cold and warm runs. Browser frame rates, field Core Web Vitals, real database timings and the practical acceptance checks remain open.

**Acceptance** — Move five layers in a large slider, then undo once. Resize and rotate with Shift, cancel with Escape and verify the original layout. Change a field and immediately switch tabs, then return and save. Check recovery after an interrupted save and verify that changing sliders keeps drafts separate.
