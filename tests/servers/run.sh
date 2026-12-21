#!/usr/bin/env bash
# Runs one server of this folder in its container image, with this repository at /app and the
# library at PQCA_LIBRARY, and checks it. Usage (in the container): run.sh workerman|swoole|frankenphp
set -euo pipefail
cd /app
log=$(mktemp)
if ! php -m | grep -qx FFI || { [ "$1" = workerman ] && ! php -m | grep -qx pcntl; }; then
  { apt-get update && apt-get install -y libffi-dev && docker-php-ext-install -j4 ffi pcntl; } >"$log" 2>&1 \
    || { cat "$log"; exit 1; }
fi
case $1 in
  workerman) php tests/servers/workerman.php start >"$log" 2>&1 & expect="forked allowed" path=/ ;;
  swoole) php tests/servers/swoole.php >"$log" 2>&1 & expect="forked allowed" path=/ ;;
  frankenphp) frankenphp run --config tests/servers/Caddyfile >"$log" 2>&1 &
    expect="none refused" path=/frankenphp-worker.php ;;
  *) exit 2 ;;
esac
# shellcheck disable=SC2086
bash tests/servers/check.sh "http://127.0.0.1:18110$path" $expect || { cat "$log"; exit 1; }
