#!/usr/bin/env bash
# Two independent throw-away WordPress databases, domains and upload roots. No dev-site data.
set -euo pipefail
cd "$(dirname "$0")/.."
export SWS_TEST_DB_HOST=127.0.0.1
M5_TEMP="$(mktemp -d)"
trap 'rm -rf "$M5_TEMP"' EXIT
sql='CREATE DATABASE IF NOT EXISTS sws_packages_source CHARACTER SET utf8mb4; CREATE DATABASE IF NOT EXISTS sws_packages_target CHARACTER SET utf8mb4'
if [ "${SWS_TEST_DB_EXTERNAL:-0}" = 1 ]; then
  MYSQL_PWD="${SWS_TEST_DB_PASSWORD:?}" mariadb --no-defaults --protocol=TCP --host=127.0.0.1 \
    --port="${SWS_TEST_DB_PORT:?}" --user="${SWS_TEST_DB_USER:?}" -e "$sql"
else
  bin/test-db.sh start
  mariadb --socket="${SWS_TEST_DB_DIR:-/tmp/sws-test-db}/mysql.sock" -uroot -e "$sql"
fi
SWS_WP_TEST_DB_NAME=sws_packages_source SWS_M5_ROUNDTRIP=source SWS_M5_PACKAGE="$M5_TEMP/package.zip" \
  composer test:wp -- --filter test_cross_installation_roundtrip
SWS_WP_TEST_DB_NAME=sws_packages_target SWS_M5_ROUNDTRIP=target SWS_M5_PACKAGE="$M5_TEMP/package.zip" \
  composer test:wp -- --filter test_cross_installation_roundtrip
