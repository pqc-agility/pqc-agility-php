#!/usr/bin/env bash
# Runs one server of this folder in its container image, with this repository at /app and the
# library at PQCA_LIBRARY, and checks it. Usage (in the container): run.sh workerman|swoole|frankenphp|amphp
set -euo pipefail
cd /app
log=$(mktemp) answers=$(mktemp)
if ! php -m | grep -qx FFI || { [ "$1" = workerman ] || [ "$1" = amphp ]; } && ! php -m | grep -qx pcntl; then
  { apt-get update && apt-get install -y libffi-dev && docker-php-ext-install -j4 ffi pcntl; } >"$log" 2>&1 \
    || { cat "$log"; exit 1; }
fi
if [ -n "${PQCA_TEST_PG_HOST:-}" ]; then
  settings=$(php tests/web/setup.php shell)
  eval "$settings"
fi
case $1 in
  workerman) php tests/servers/workerman.php start >"$log" 2>&1 & expect="forked allowed" path=/ ;;
  swoole) php tests/servers/swoole.php >"$log" 2>&1 & expect="forked allowed" path=/ ;;
  amphp) php tests/servers/amphp.php >"$log" 2>&1 & expect="forked allowed" path=/ ;;
  frankenphp) frankenphp run --config tests/servers/Caddyfile >"$log" 2>&1 &
    expect="none refused" path=/frankenphp-worker.php ;;
  *) exit 2 ;;
esac
# shellcheck disable=SC2086
bash tests/servers/check.sh "http://127.0.0.1:18110$path" $expect || { cat "$log"; exit 1; }

# AMPHP: while every worker process is blocked for 2 s (as by a slow Engine call), the event loops
# of the server processes must keep answering Core requests.
if [ "$1" = amphp ]; then
  waits=$(mktemp)
  seq 8 | xargs -P 8 -I{} curl -s "http://127.0.0.1:18110/?wait" >"$waits" &
  blocked=$!
  sleep 0.5
  slowest=$(seq 40 | xargs -P 4 -I{} curl -s -o /dev/null -w '%{time_total}\n' "http://127.0.0.1:18110/" | sort -n | tail -1)
  wait "$blocked"
  waited=$(grep -c '^waited' "$waits" || true)
  echo "amphp: $waited of 8 waits done; slowest of 40 Core requests during them: $slowest s"
  [ "$waited" = 8 ] && awk -v s="$slowest" 'BEGIN { exit !(s < 0.5) }' || { cat "$log"; exit 1; }
fi

# Three bursts with a database. In the pauses, the caller ends idle connections (see ci.yml), as a
# database restart would: no request may fail.
[ -n "${PQCA_TEST_PG_HOST:-}" ] || exit 0
for burst in 1 2 3; do
  seq 400 | xargs -P 8 -n 50 sh -c 'for _ in "$@"; do curl -s "$0"; done' "http://127.0.0.1:18110$path?engine" >"$answers"
  ok=$(grep -c '^ok ' "$answers" || true)
  echo "engine, burst $burst: $ok of 400 correct, $(grep -o 'worker=[^ ]*' "$answers" | sort -u | wc -l) workers," \
    "median $(grep -o 'ms=[0-9.]*' "$answers" | cut -c4- | sort -n | sed -n 200p) ms, slowest $(grep -o 'ms=[0-9.]*' "$answers" | cut -c4- | sort -n | tail -1) ms"
  [ "$ok" = 400 ] || { grep -v '^ok ' "$answers" | cut -c1-200 | sort | uniq -c | head -5; cat "$log"; exit 1; }
  sleep 5
done
