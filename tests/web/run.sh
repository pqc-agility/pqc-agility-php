#!/usr/bin/env bash
# Web requests with PHP's default `ffi.enable=preload`: the preloaded package works, and the
# application's own code still cannot use FFI. Needs PQCA_LIBRARY and an unprivileged user name.
set -euo pipefail
cd "$(dirname "$0")/../.."
php -d ffi.enable=preload -d opcache.enable=1 -d opcache.enable_cli=1 \
  -d opcache.preload="$PWD/preload.php" -d opcache.preload_user="${1:-www-data}" \
  -S 127.0.0.1:18099 tests/web/index.php >/tmp/pqca-web.log 2>&1 &
server=$!
trap 'kill $server' EXIT
for _ in $(seq 1 40); do
  body=$(curl -s http://127.0.0.1:18099/) && [ -n "$body" ] && break
  sleep 0.25
done
echo "$body"
if ! grep -qx "application-ffi=refused" <<<"$body" \
  || ! grep -qx "digest=ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad" <<<"$body"; then
  cat /tmp/pqca-web.log
  exit 1
fi
