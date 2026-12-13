#!/usr/bin/env bash
# Builds an installable WordPress plugin ZIP: compiled editor/runtime + production autoloader.
# Usage: bin/build-zip.sh [output-dir]   (needs composer and node/npm on the BUILD machine only)
# The bundles are always rebuilt from the current sources so a release never ships stale assets;
# SWS_SKIP_ASSET_BUILD=1 reuses build/, but only when it is newer than every file in assets/.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
NAME=sw-sliderman

if [ "${SWS_SKIP_ASSET_BUILD:-0}" = "1" ] && [ -f "$ROOT/build/editor/editor.js" ] \
  && [ -z "$(find "$ROOT/assets" "$ROOT/package-lock.json" -newer "$ROOT/build/editor/editor.js" -print -quit)" ]; then
  echo ">> reusing built assets (SWS_SKIP_ASSET_BUILD=1, assets are up to date)"
else
  echo ">> building editor and runtime"
  (cd "$ROOT" && npm ci && npm run build)
fi

echo ">> assembling plugin tree"
mkdir -p "$STAGE/$NAME"
# The index limits the file list. Read bytes from the checkout so the signing workflow can
# embed the public key before packaging. Generated assets come from the known build outputs.
git -C "$ROOT" ls-files -z -- \
  LICENSE README.md sw-sliderman.php uninstall.php composer.json composer.lock \
  docs fonts includes schemas src templates 'languages/*.mo' 'languages/*.json' \
  ':(exclude)docs/adr/**' ':(exclude)languages/src/**' > "$STAGE/tracked"
rsync --from0 --files-from="$STAGE/tracked" --links "$ROOT/" "$STAGE/$NAME/"
(
  cd "$ROOT"
  find build/admin build/block build/editor build/gpu build/runtime \
    -type d -name '.*' -prune -o -type f ! -name '.*' -print0
) > "$STAGE/compiled"
rsync --from0 --files-from="$STAGE/compiled" "$ROOT/" "$STAGE/$NAME/"
if [ -n "$(find "$STAGE/$NAME" -type l -print -quit)" ]; then
  echo "Unexpected symlink in release inputs" >&2
  exit 1
fi

echo ">> installing the production autoloader"
(cd "$STAGE/$NAME" && composer validate --strict && composer install --no-dev --prefer-dist --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --no-scripts)
rm -f "$STAGE/$NAME/composer.lock"
php "$ROOT/tests/package-smoke.php" "$STAGE/$NAME"

mkdir -p "$OUT"
VERSION="$(grep -m1 "Version:" "$ROOT/sw-sliderman.php" | awk '{print $NF}')"
# Normalize ZIP metadata and entry order for identical outputs from identical inputs.
export LC_ALL=C TZ=UTC
find "$STAGE/$NAME" -type f -exec chmod 0644 {} +
find "$STAGE/$NAME" -type d -exec chmod 0755 {} +
find "$STAGE/$NAME" -exec touch -t 198001010000 {} +
(cd "$STAGE" && find "$NAME" -type f -print | sort | zip -qX "$STAGE/package.zip" -@)
mv -f "$STAGE/package.zip" "$OUT/$NAME-$VERSION.zip"
echo ">> $OUT/$NAME-$VERSION.zip"
