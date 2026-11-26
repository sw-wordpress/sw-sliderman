#!/usr/bin/env bash
# Test the built ZIP against disposable installations. Never uses a checkout's wp-config.php.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$PWD"
ZIP="$(realpath "$1")"
TEMP="$(mktemp -d)"
DATA="$TEMP/database"
SITE="$TEMP/original"
RESTORED="$TEMP/restored"
SUFFIX="$(basename "$TEMP" | tr -cd 'a-zA-Z0-9')"
DATABASE="sws_release_$SUFFIX"
RESTORE_DB="sws_restore_$SUFFIX"
TEST_USER=sws-release-admin
TEST_PASSWORD="$(openssl rand -hex 24)"
HTTP_PORT=33187
ORIGIN="http://localhost:$HTTP_PORT"
STARTED_DB=0
DBS_CREATED=0
SERVER_PID=''
BROWSER_FAILED=0

if [ "${SWS_TEST_DB_EXTERNAL:-0}" = 1 ]; then
  # CI's disposable database service exposes the test server on loopback.
  : "${SWS_TEST_DB_PORT:?}" "${SWS_TEST_DB_USER:?}" "${SWS_TEST_DB_PASSWORD:?}"
else
  export SWS_TEST_DB_DIR="$DATA" SWS_TEST_DB_PORT=33186 SWS_TEST_DB_USER=sws SWS_TEST_DB_PASSWORD=sws
fi
db() {
  MYSQL_PWD="$SWS_TEST_DB_PASSWORD" mariadb --no-defaults --protocol=TCP --host=127.0.0.1 --port="$SWS_TEST_DB_PORT" --user="$SWS_TEST_DB_USER" "$@"
}
cleanup() {
  if [ -n "$SERVER_PID" ]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  if [ "$DBS_CREATED" = 1 ]; then
    db -e "DROP DATABASE IF EXISTS $DATABASE; DROP DATABASE IF EXISTS $RESTORE_DB" || true
  fi
  if [ "$STARTED_DB" = 1 ]; then
    bash bin/test-db.sh stop
  fi
  rm -rf "$TEMP"
}
trap cleanup EXIT
if [ "${SWS_TEST_DB_EXTERNAL:-0}" != 1 ]; then
  STARTED_DB=1
  bash bin/test-db.sh start
fi
db -e "CREATE DATABASE $DATABASE CHARACTER SET utf8mb4; CREATE DATABASE $RESTORE_DB CHARACTER SET utf8mb4"
DBS_CREATED=1

wp_at() {
  local site_path="$1"
  shift
  wp --path="$site_path" "$@"
}
configure() {
  local site_path="$1" database_name="$2"
  mkdir -p "$site_path/wp-content/plugins"
  rsync -a --exclude='/wp-config.php' --exclude='/wp-content/plugins' \
    --exclude='/wp-content/mu-plugins' --exclude='/wp-content/uploads' \
    --exclude='/wp-content/upgrade*' tests/wp/vendor/johnpbloch/wordpress-core/ "$site_path/"
  wp_at "$site_path" config create --dbname="$database_name" --dbuser="$SWS_TEST_DB_USER" --dbpass="$SWS_TEST_DB_PASSWORD" --dbhost="127.0.0.1:$SWS_TEST_DB_PORT" --skip-salts
  wp_at "$site_path" config set WP_HTTP_BLOCK_EXTERNAL true --raw
  wp_at "$site_path" config set DISABLE_WP_CRON true --raw
}
fixture() {
  local site_path="$1"
  SWS_RESTORE_FIXTURE="$ROOT/tests/wp/data-restore.php" SWS_RESTORE_MODE="$2" \
    SWS_RESTORE_SLIDER="${3:-}" SWS_RESTORE_PACKAGE="$TEMP/slider-package.zip" \
    wp_at "$site_path" --user="$TEST_USER" eval 'require getenv( "SWS_RESTORE_FIXTURE" );'
}
configure "$SITE" "$DATABASE"
wp_at "$SITE" core install --url="$ORIGIN" --title='Sliderman release test' --admin_user="$TEST_USER" --admin_password="$TEST_PASSWORD" --admin_email=admin@example.test --skip-email
wp_at "$SITE" plugin install "$ZIP" --activate
SLIDER="$(fixture "$SITE" seed)"
fixture "$SITE" snapshot "$SLIDER" > "$TEMP/before.json"

if [ "${SWS_TEST_BROWSER:-0}" = 1 ]; then
  wp_at "$SITE" rewrite structure '/%postname%/'
  php -S "localhost:$HTTP_PORT" -t "$SITE" "$ROOT/tests/wp/release-router.php" > "$TEMP/server.log" 2>&1 &
  SERVER_PID=$!
  curl --fail --silent --show-error --max-time 2 --retry 5 --retry-connrefused "$ORIGIN/" > /dev/null
  code="$(curl --silent --show-error --write-out '%{http_code}' --output "$TEMP/anonymous.json" "$ORIGIN/wp-json/sw-sliderman/v1/sliders/$SLIDER")"
  case "$code" in
    401|403) ;;
    *) echo "Unexpected anonymous draft response: $code" >&2; exit 1 ;;
  esac
  if grep -Fq 'Later draft' "$TEMP/anonymous.json"; then
    echo 'Draft content was exposed to an anonymous request.' >&2
    exit 1
  fi
  fixture "$SITE" export "$SLIDER"
  (
    cd "$TEMP"
    SWS_E2E_URL="$ORIGIN" SWS_E2E_USER="$TEST_USER" SWS_E2E_PASSWORD="$TEST_PASSWORD" \
      SWS_E2E_PACKAGE="$TEMP/slider-package.zip" node "$ROOT/tests/e2e/packages.mjs"
  ) || BROWSER_FAILED=1
  wp_at "$SITE" user meta update "$TEST_USER" locale de_DE
  for browser_test in editor parity block gpu-editor; do
    WP_ROOT="$SITE" SWS_E2E_PREINSTALLED_FONT=1 node "tests/e2e/$browser_test.mjs" "$TEMP/screenshots" || BROWSER_FAILED=1
  done
  kill "$SERVER_PID"
  wait "$SERVER_PID" 2>/dev/null || true
  SERVER_PID=''
fi

MYSQL_PWD="$SWS_TEST_DB_PASSWORD" mariadb-dump --no-defaults --protocol=TCP --host=127.0.0.1 --port="$SWS_TEST_DB_PORT" --user="$SWS_TEST_DB_USER" --single-transaction "$DATABASE" > "$TEMP/database.sql"
tar -C "$SITE/wp-content" -cf "$TEMP/uploads.tar" uploads

# Native WordPress deactivation and default uninstall preserve all content and files.
wp_at "$SITE" plugin deactivate sw-sliderman
wp_at "$SITE" plugin uninstall sw-sliderman
test ! -e "$SITE/wp-content/plugins/sw-sliderman"
wp_at "$SITE" plugin install "$ZIP" --activate
fixture "$SITE" snapshot "$SLIDER" > "$TEMP/reinstalled.json"
cmp "$TEMP/before.json" "$TEMP/reinstalled.json"

# With explicit consent, only Sliderman's own data is removed.
wp_at "$SITE" option update sws_delete_data_on_uninstall 1
wp_at "$SITE" plugin deactivate sw-sliderman
wp_at "$SITE" plugin uninstall sw-sliderman
test ! -e "$SITE/wp-content/uploads/sw-sliderman"
test "$(db -N "$DATABASE" -e "SELECT COUNT(*) FROM wp_posts WHERE post_type IN ('sw_slider','sw_slider_font') OR (post_type = 'revision' AND post_parent = $SLIDER)")" = 0
test "$(db -N "$DATABASE" -e "SELECT COUNT(*) FROM wp_posts WHERE post_type = 'attachment'")" -gt 0

# Restore into another document root and a new database from the two backup artifacts.
configure "$RESTORED" "$RESTORE_DB"
unzip -q "$ZIP" -d "$RESTORED/wp-content/plugins"
db "$RESTORE_DB" < "$TEMP/database.sql"
tar -C "$RESTORED/wp-content" -xf "$TEMP/uploads.tar"
fixture "$RESTORED" snapshot "$SLIDER" > "$TEMP/restored.json"
cmp "$TEMP/before.json" "$TEMP/restored.json"
echo 'Release ZIP, native uninstall and database/uploads backup restore passed.'
exit "$BROWSER_FAILED"
