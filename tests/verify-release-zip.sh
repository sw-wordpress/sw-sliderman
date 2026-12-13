#!/usr/bin/env bash
# Exercise the real packaging command with ignored input and changing mtimes.
set -euo pipefail
cd "$(dirname "$0")/.."
temp="$(mktemp -d)"
ignored=''
trap 'rm -rf "$temp"; if [ -n "$ignored" ]; then rm -f "$ignored"; fi' EXIT
ignored="$(mktemp --suffix=.log "$PWD/docs/sws-release-test.XXXXXX")"
git check-ignore -q "$ignored"
printf 'local build fixture\n' > "$ignored"
export SWS_SKIP_ASSET_BUILD=1
bash bin/build-zip.sh "$temp/first"
touch -t 202601010000 "$ignored"
bash bin/build-zip.sh "$temp/second"
cmp "$temp"/first/sw-sliderman-*.zip "$temp"/second/sw-sliderman-*.zip
unzip -Z1 "$temp"/first/sw-sliderman-*.zip > "$temp/entries"
if grep -Fq "$(basename "$ignored")" "$temp/entries"; then
  echo 'A locally ignored file was packaged.' >&2
  exit 1
fi
php tests/verify-built-release.php "$temp"/first/sw-sliderman-*.zip
if [ -n "${1:-}" ]; then
  mkdir -p "$1"
  cp "$temp"/first/sw-sliderman-*.zip "$1/"
fi
