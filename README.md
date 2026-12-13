# SW Sliderman

*Open source by Stefan Warnat – free to use, free to change, better together.*

[![Release](https://img.shields.io/github/v/release/sw-wordpress/sw-sliderman?sort=semver)](https://github.com/sw-wordpress/sw-sliderman/releases)
[![CI](https://github.com/sw-wordpress/sw-sliderman/actions/workflows/tests.yml/badge.svg)](https://github.com/sw-wordpress/sw-sliderman/actions/workflows/tests.yml)
[![Coverage](https://sonarcloud.io/api/project_badges/measure?project=sw-wordpress_sw-sliderman&metric=coverage)](https://sonarcloud.io/summary/overall?id=sw-wordpress_sw-sliderman)
[![SonarQube Issues](https://sonarcloud.io/api/project_badges/measure?project=sw-wordpress_sw-sliderman&metric=vulnerabilities)](https://sonarcloud.io/project/issues?id=sw-wordpress_sw-sliderman&impactSoftwareQualities=SECURITY&resolved=false)
![PHPStan level 8](https://img.shields.io/badge/phpstan%20level-8%20of%209-brightgreen?style=flat-square&logo=php)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4?style=flat-square&logo=php&logoColor=white)
![WordPress 6.6+](https://img.shields.io/badge/WordPress-6.6%2B-21759b?style=flat-square&logo=wordpress&logoColor=white)
[![License GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-blue?style=flat-square)](https://www.gnu.org/licenses/gpl-2.0.html)

Responsive layer [slider](https://en.wikipedia.org/wiki/Slider_(computing)) for WordPress with a visual editor
and locally hosted [Google Fonts](https://en.wikipedia.org/wiki/Google_Fonts).
Preview in early development, not ready for production sites.

## User documentation

[User guide](https://sw-wordpress.github.io/sw-sliderman/) · [Guide sources](pages/index.md) · [Changelog](pages/Changelog.md)

The guide covers installation, the editor, responsive layouts, playback/effects, local fonts and slider packages. Publication requires the documentation workflow on `master` and **Settings → Pages → Source → GitHub Actions**; the site is not confirmed published yet. Maintainer build/deployment instructions and the evidence-based page plan: [pages/README.md](pages/README.md).

## Features

- **Visual editor** — Place text, image and button layers on slides directly on the canvas.
- **Desktop, tablet and mobile layouts** — Adjust single properties per screen size; everything else is inherited.
- **Drafts and revisions** — Visitors only see the published version; earlier revisions can be restored.
- **Local Google Fonts** — Fonts are downloaded once to your server; visitors never contact Google.
- **Local templates and portable ZIPs** — Start from three bundled examples or transfer sliders with images, local fonts and licenses. [Import/export guide](docs/packages.md).
- **Lightweight frontend** — Sliders are shown without jQuery or other script libraries.

## Languages

English, German.

## Usage

1. Optional: open **Sliderman → Fonts** and click **Install** next to a font family.
2. Open **Sliderman → Sliders**, click **New slider**, enter a name and click **Create and edit**.
3. Use **Add slide** and **Add layer** (Text, Image, Button), switch between **Desktop**, **Tablet** and **Mobile**
   to fine-tune the layout, then click **Save** and **Publish**.
4. Click **Copy embed code** in the slider list and paste the shortcode into a page, e.g. `[sw_slider id="123"]`. Alternatives with the same renderer: the block **SW SliderMan** (`sw-sliderman/slider`, slider picker in the block sidebar) and, in theme templates, `sws_render_slider( 123 );` (`sws_render_slider( 123, false )` only returns the markup). Only published sliders are rendered; editors see a note for unavailable ones, visitors nothing.
   Several sliders per page are fine; drafts are never shown.

## Configuration

### Requirements

PHP 8.2+ with JSON (`ZipArchive` for slider packages), WordPress 6.6+, MySQL or MariaDB with InnoDB tables. Single-site is the supported installation mode.

### Settings

**Offline mode** under **Sliderman → Fonts → Font downloads** blocks new font downloads.
Installed fonts keep working. Access is controlled by the capabilities `sws_edit_sliders`, `sws_publish_sliders`,
`sws_manage_fonts` and `sws_import_sliders`, granted to administrators on activation/upgrade. Imports also require media upload permission.

The plugin has no `wp-config.php` constants of its own.

### Deletion and recovery

Deactivation and default uninstall preserve sliders, revisions, published layouts and local fonts. On single-site installations, **Settings → General → SW Sliderman data** can explicitly enable permanent removal when WordPress deletes the plugin. Media Library files stay in place. Multisite deletion preserves slider data.

Back up the WordPress database and the complete uploads directory from the same point in time, including the `sw-sliderman` subdirectory and Media Library files. Restore both to a test installation with the same plugin version. Check the published slider, its current draft and revisions, images and local fonts before switching traffic.

### Plugin updates

GitHub update checks and their local status appear in the SW Sliderman row under **Plugins → Installed Plugins**, including network administration. Installation uses WordPress' native manual update actions; automatic installation is blocked. The public trust keyring contains `sw-sliderman-2026-11`. Existing installations still need this key through a trusted distribution path; release signing and protected GitHub configuration are required: [setup, copyable commands and release operation](docs/GITHUB-UPDATES-BETRIEB.md).

### Release command

After review, on a clean checkout of the approved branch:

```bash
make release VERSION=0.1.1
```

This synchronizes the plugin header and `SWS_VERSION`, commits a version change, creates an annotated tag and atomically pushes branch and tag to `origin`. GitHub tests the tagged commit before the protected build, signing and publication job. An unchanged current version may be tagged without an empty commit. Dirty worktrees, downgrades, inconsistent versions and existing tags abort. Versions may use `X.Y.Z` or `X.Y.Z.W`. A rejected atomic push leaves the local release commit/tag for inspection and publishes neither remote ref. See [release prerequisites](docs/GITHUB-UPDATES-BETRIEB.md#release-und-vertrauensstart).

### Background tasks

Font installations and catalog updates run via WP-Cron. While **Sliderman → Fonts** is open, the page processes
queued jobs itself, so downloads also work with `DISABLE_WP_CRON`. Confirmed package imports likewise use Cron and a browser fallback; their status survives a reload of the same tab.

### Integrations

- **Google Fonts** — Only when an administrator installs a font or updates the catalog, the server downloads it
  from `fonts.googleapis.com`/`fonts.gstatic.com` and its license from the [google/fonts](https://github.com/google/fonts)
  repository. Visitors and the editor only load font files from your own site.

### Deactivation and removal

Deactivating keeps all sliders, revisions, fonts and settings. Deleting the plugin only removes its capabilities
and version marker; sliders, revisions and installed fonts (`wp-content/uploads/sw-sliderman/`) stay and must be
removed manually if no longer needed.

## Troubleshooting

| Problem | Solution |
|---|---|
| Notice "The SW Sliderman editor has not been built". | Install the release ZIP instead of the repository source. |
| Font installation stays queued. | Keep **Sliderman → Fonts** open or click **Continue processing**; check that **Offline mode** is off. |
| "Upload origin differs: local font loading is disabled." | A CDN or offload plugin serves uploads from another domain; serve `uploads/sw-sliderman/` from your site. |

## Built with AI

This plugin was implemented with AI assistance. Why it exists and how AI is used:
[sw-wordpress manifest](https://github.com/sw-wordpress/.github/blob/main/profile/README.md).

AI agents must follow the project rules before changing code:

- Rules and mandatory coverage: [AGENTS.md](AGENTS.md), [CODE-STYLE.md](CODE-STYLE.md)
- Architecture and milestones: [PLAN.md](PLAN.md), current status: [TODO.md](TODO.md)
- Decisions and technical details: [docs/](docs/) (ADRs in [docs/adr/](docs/adr/))
- README structure: [README-STANDARD.md](https://github.com/sw-wordpress/sw-securelogin/blob/master/docs/README-STANDARD.md)

## Development

Requirements: PHP 8.2+, Composer, Node.js 22.22.2+ (22.x), 24.15+ (24.x) or 26+ with npm; MariaDB for the WordPress test suite. `.nvmrc` selects Node 22.

```sh
composer install && npm ci
npm run build            # build/editor + build/runtime (+ bundle checks)
composer check           # phpcs (WPCS), phpstan level 8, phpunit unit/contract tests
npm run lint && npm run typecheck && npm test
bin/test-db.sh start && (cd tests/wp && composer install) && composer test:wp
bin/i18n.sh check
node tests/e2e/editor.mjs   # full flow against the local dev site
bin/build-zip.sh            # release ZIP (tracked files only)
```

Every change needs tests; line coverage must stay above 80 % for PHP and JavaScript/TypeScript
(`npm run coverage`, `composer coverage`). GitHub Actions run all checks; SonarQube Cloud needs the secret
`SONAR_TOKEN` and the variable `SONAR_ORGANIZATION`. Status, CI and coverage details:
[docs/development.md](docs/development.md); also [document model](docs/document-model.md),
[REST API](docs/rest-api.md), [translations](docs/translations.md), [font testing](docs/font-testing.md).

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) — see [LICENSE](LICENSE).

Bundled third-party components (in `build/editor/`; license notices in the bundle headers and upstream repositories):

- [Vue](https://github.com/vuejs/core) — MIT
- [Vue Router](https://github.com/vuejs/router) — MIT
- [Pinia](https://github.com/vuejs/pinia) — MIT
- [Quasar](https://github.com/quasarframework/quasar) — MIT
- [Quasar Extras](https://github.com/quasarframework/quasar/tree/dev/extras) — MIT; contained Material Icons Round font — Apache-2.0
- [Inter](https://github.com/rsms/inter) font via Fontsource — OFL-1.1
- [JetBrains Mono](https://github.com/JetBrains/JetBrainsMono) font via Fontsource — OFL-1.1

`fonts/catalog.json` contains font metadata from [google/fonts](https://github.com/google/fonts). Google Fonts are
not bundled; each installed font keeps its license as `LICENSE.txt` in `wp-content/uploads/sw-sliderman/fonts/`.
