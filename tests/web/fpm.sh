#!/usr/bin/env bash
# nginx in front of PHP-FPM, with PHP's default `ffi.enable=preload`: the preloaded package works,
# the application's own code still cannot use FFI, parallel requests succeed, and the workers do not
# grow. With PQCA_TEST_PG_HOST set, also protects and opens fields in PostgreSQL and prints timings.
# Usage: fpm.sh <php-fpm binary> <unprivileged user>. Needs nginx, curl, and PQCA_LIBRARY.
set -euo pipefail
cd "$(dirname "$0")/../.."
fpm=$1 user=$2 dir=$(mktemp -d) url=http://127.0.0.1:18101
chmod 755 "$dir"
pids=()
finish() { kill "${pids[@]}" 2>/dev/null || true; wait 2>/dev/null || true; rm -rf "$dir"; }
fail() { echo "FAILED: $1"; cat "$dir"/*.log; exit 1; }
trap finish EXIT

cat >"$dir/fpm.conf" <<CONF
[global]
error_log = $dir/fpm.log
daemonize = no
[www]
user = $user
listen = 127.0.0.1:18100
pm = static
pm.max_children = 4
catch_workers_output = yes
env[PQCA_LIBRARY] = "$PQCA_LIBRARY"
CONF
if [ -n "${PQCA_TEST_PG_HOST:-}" ]; then
  php -d ffi.enable=1 tests/web/setup.php >>"$dir/fpm.conf"
fi
cat >"$dir/nginx.conf" <<CONF
daemon off;
pid $dir/nginx.pid;
error_log $dir/nginx.log;
events {}
http {
  access_log off;
  client_body_temp_path $dir/body; proxy_temp_path $dir/proxy; fastcgi_temp_path $dir/fastcgi;
  uwsgi_temp_path $dir/uwsgi; scgi_temp_path $dir/scgi;
  server {
    listen 127.0.0.1:18101;
    location ~ ^/(index|engine)\.php$ {
      fastcgi_pass 127.0.0.1:18100;
      fastcgi_param REQUEST_METHOD \$request_method;
      fastcgi_param SCRIPT_FILENAME $PWD/tests/web/\$1.php;
    }
  }
}
CONF
"$fpm" -y "$dir/fpm.conf" -d ffi.enable=preload -d opcache.enable=1 \
  -d opcache.preload="$PWD/preload.php" -d opcache.preload_user="$user" >"$dir/fpm-out.log" 2>&1 &
pids+=($!)
nginx -e "$dir/nginx.log" -c "$dir/nginx.conf" >"$dir/nginx-out.log" 2>&1 &
pids+=($!)
for _ in $(seq 1 40); do curl -sf -o /dev/null "$url/index.php" && break; sleep 0.25; done

body=$(curl -sf "$url/index.php") || fail "no answer"
echo "$body"
grep -qx "application-ffi=refused" <<<"$body" || fail "the application can use FFI"

want=digest=ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad
load() { seq "$1" | xargs -P 8 -I{} curl -s "$url/index.php" | grep -cx "$want" || true; }
memory() { ps -o rss= --ppid "${pids[0]}" | awk '{s += $1} END {print s}'; }
[ "$(load 200)" = 200 ] || fail "parallel requests"
before=$(memory)
[ "$(load 1000)" = 1000 ] || fail "parallel requests"
after=$(memory)
echo "1200 parallel requests answered; memory of 4 workers: $before KiB, then $after KiB"
[ $((after - before)) -lt 8192 ] || fail "the workers grow"

if [ -n "${PQCA_TEST_PG_HOST:-}" ]; then
  seq 40 | xargs -P 4 -I{} curl -s "$url/engine.php" >"$dir/engine.txt"
  [ "$(grep -c '^ok ' "$dir/engine.txt")" = 40 ] || { cat "$dir/engine.txt"; fail "requests with a database"; }
  for part in open first next; do
    sed -E "s/.* $part=([0-9.]+).*/\1/" "$dir/engine.txt" | sort -n | sed -n 20p | sed "s/^/engine, median ms, $part: /"
  done
fi
