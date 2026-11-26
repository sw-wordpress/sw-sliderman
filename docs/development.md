# Development

Status: M0 accepted; M1 foundation and persistence implemented; evidence and remaining milestones in [TODO.md](../TODO.md). The editor uses Vue 3 + Quasar (no Quasar CLI) in the design of sw-backupit; the frontend runtime has no dependencies.

| Area | Tooling | Command |
| --- | --- | --- |
| PHP style | PHPCS + WordPressCS 3 + PHPCompatibilityWP (`phpcs.xml.dist`) | `composer cs` / `composer cs:fix` |
| PHP types | PHPStan level 8 + phpstan-wordpress | `composer stan` |
| PHP unit/contract | PHPUnit 11, no WordPress (`tests/php`) | `composer test` |
| WordPress integration | wp-phpunit, PHPUnit 9.6 (`tests/wp`), private MariaDB | `bin/test-db.sh start`, `composer test:wp` |
| TS/Vue | ESLint 10, Prettier, vue-tsc (strict, `exactOptionalPropertyTypes`) | `npm run lint`, `npm run typecheck` |
| TS unit/contract | Vitest + jsdom (`tests/unit`) | `npm test` |
| Build | Vite 8 + Vue plugin 6 + Quasar plugin 2: editor/GPU modules (ES), runtime/effects/GPU platform/admin (IIFE) | `npm run build` |
| Block files | `assets/block` copied to `build/block` (shipped; `assets/` is not) | `node bin/build-block.mjs` (part of the build) |
| Bundle guard | runtime budget, import boundary, no remote fonts, scoped admin CSS | `node bin/check-bundles.mjs` (part of the build) |
| E2E | Playwright against the local site | `node tests/e2e/editor.mjs` |
| Preview/Website-Vergleich (M3.24) | Playwright, Referenzdokument auf drei Breiten (1180/820/375 px); Toleranz 1 px + 0,1 % der Containerbreite, Schrift 0,6 px; legt `E2E Parity*`-Slider an und entfernt sie | `node tests/e2e/parity.mjs` |
| Hero effects | Native Chromium at desktop/tablet/mobile widths; no WordPress writes (after build) | `node tests/e2e/hero-effects.mjs` |
| Accessibility regressions | Playwright, intercepted fixture, no WordPress writes (after build) | `node tests/e2e/accessibility.mjs` |
| Block in the block editor | Playwright against the dev site (creates and removes `E2E Block*` sliders/pages) | `node tests/e2e/block.mjs` |
| Runtime regressions | Playwright with intercepted fixtures, no WordPress writes (after build) | `node tests/e2e/runtime-regressions.mjs` |

The locked toolchain requires Node 22.22.2+ (22.x), 24.15+ (24.x) or 26+ (`engines.node`, constrained by jsdom 31); `.nvmrc` and CI use Node 22. Run `nvm install && nvm use` before `npm ci`.

TypeScript stays on the supported JS-API release 6.0.3 established by [PR #18](https://github.com/sw-wordpress/sw-sliderman/pull/18). Issue #2's earlier 5.9 instruction is obsolete: `typescript-eslint` supports TypeScript <6.1 and the typecheck passes with 6.0.3; Dependabot still ignores the native TypeScript 7 compiler.

Vite configs use `rolldownOptions`, `codeSplitting`, `import.meta.dirname` and explicit local `.ts` imports. Rolldown does not support `renderDynamicImport`; `tools/versionedEffects.ts` uses `renderChunk` before hashing to retain the central plugin version on lazy editor imports. `tests/unit/build-toolchain.test.ts` and `tests/e2e/editor-effects-version.mjs` guard this behavior.

`vue-tsc` stays pinned to 3.3.13 until the [3.3.14 template codegen regression](https://github.com/vuejs/language-tools/issues/6322) is fixed; URL strings in template attributes otherwise produce false `.value` errors.

## Contract fixtures

`tests/fixtures/documents/valid/*.json`, `documents/invalid.json` (patch cases with exact expected issues), `css/basic.json` (golden layout/CSS, regenerate with `php bin/contract-fixtures.php` and review the diff), `schedule/basic.json`, `fonts/*.css` (recorded CSS2 API responses); static Lato WOFF2 fixtures include their OFL license.

## Admin CSS isolation

As in sw-backupit: the app mounts in `#sw-sliderman-app` with `.sws-root`; Quasar CSS is rewritten to `.sws-root …` by `tools/postcssScope.ts`; portals get the root class. The editor canvas renders the frontend markup (`.sws-slider`) with the same runtime stylesheet.


## M1 persistence verification

`tests/wp/tests/SliderRestTest.php` covers separate recovery autosaves, revision restoration, duplicate identity remapping, private preview authorization, rejected unknown schemas, missing media/font files, failed publication storage, and rollback after metadata failures. `tests/wp/workers/save.php` starts two independent WordPress/database processes against the private test database; exactly one can save the same expected version. The test harness ends its own repeatable-read snapshot before observing those external writes.

The repository owns InnoDB transaction boundaries and requires named-lock support. Do not call it from a caller-owned transaction. The plugin uses no external database executable at runtime; `bin/test-db.sh` is development tooling only. When a temporary test database exits with its command session, start it and run the suite in the same shell invocation. Use a separate `SWS_TEST_DB_DIR` and `SWS_TEST_DB_PORT` when another private instance is already using the defaults.

The local M1 browser check opened an existing slider, loaded the revisions dialog and opened its saved-draft preview; it made no slider changes. The preview returned private/no-store and noindex headers, ran the native runtime and denied an anonymous request using the same URL. Duplication/restoration effects are exercised against the isolated integration database, not the development site's sliders.

M2 local-font browser/acceptance checks: [font-testing.md](font-testing.md).

## Coverage

`npm run coverage` misst alle produktiven TS-/Vue-/JS-Dateien (auch das buildfreie Block-Skript `assets/block/editor.js`) und erzwingt mehr als 80 % Zeilenabdeckung. PHP: `composer coverage`, danach WordPress-PHPUnit mit `--coverage-clover coverage/wordpress.xml` (vom Projektroot); `php tests/coverage/merge.php coverage/unit.xml coverage/wordpress.xml` vereinigt beide Berichte und erzwingt ebenfalls > 80 %. PHP benötigt PCOV oder Xdebug, CI verwendet Xdebug. Kein produktiver Bereich ist ausgenommen. SonarQube erhält PHP-Clover und JS-LCOV aus CI-Artefakten.

## CI

`.github/workflows/tests.yml` runs PHP/JS coverage, WordPress integration and compatibility, browser flows, ZIP and recovery checks. `.github/workflows/main.yml` calls it on the tagged commit before signing or publishing. SonarQube Cloud is enabled on eligible PRs (`SONAR_TOKEN`, `SONAR_ORGANIZATION`).

After building, run `bash tests/verify-release-zip.sh dist` to check archive bytes, package contents and disposable signing. `bash bin/test-release-wordpress.sh dist/sw-sliderman-<version>.zip` tests installation, native uninstall and restore on private databases under `/tmp` (WP-CLI and the installed WordPress test dependencies required). Add `SWS_TEST_BROWSER=1` to exercise the existing WordPress Chromium flows with a local font fixture.

Package staging must be outside the web root. Keep PHP error logs outside it as well, including any explicitly configured `WP_DEBUG_LOG` file.

## Dependency security

- `tests.yml` gates PRs and releases: `composer audit --locked --no-dev` (skipped while no runtime packages are shipped) and `npm audit --omit=dev --audit-level=high`.
- `security-audit.yml` audits daily and keeps one open `security-audit` issue. `dependabot.yml` groups updates (npm, Composer, GitHub Actions); `tests/wp` is not covered.
- SonarQube is skipped for Dependabot PRs (no secrets). Enable Dependabot alerts and security updates in the repository settings.
- PHPStan level 8 (`composer stan`) covers all shipped PHP with no baseline or ignores; constants live in `tests/php/phpstan-constants.php`, `SWS_MIN_PHP`/`PHP_VERSION` are `dynamicConstantNames`. `bin/*.php` is dev tooling and not analysed.
- Node 22 is used in CI; dev-tooling `npm audit` findings are tracked separately.
- Vue Router stays on 4.6.x while 5.x pulls affected versions of picomatch into the production dependency tree. The production audit covers the upgrade path. [GHSA-fc5q-39xc-vjpf](https://github.com/advisories/GHSA-fc5q-39xc-vjpf)
