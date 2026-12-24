#!/usr/bin/env bash
# Load test of PHP servers, in containers on this machine: PostgreSQL 19 over TLS (the Rust
# repository's benchmarks/databases.sh), one server at a time (benchmarks/servers/serve.sh), and
# the load generator oha. Each request of `?engine` protects and opens a field with the database.
# Usage: benchmarks/servers.sh [server ...]   (default: fpm frankenphp swoole workerman amphp)
#   RUNTIME=nerdctl  RUST_DIR=path (default: the rust submodule)  OUT=file
#   LEVELS="10 50 100 250 500 1000" concurrent connections; SECONDS_EACH=15; REPETITIONS=3
#   SERVER_CPUS=4 (the server's container), LOAD_CPUS=2 (oha's)
# Needs oha 1.17.0 for Linux x86_64 in $RUST_DIR/target/bench/tools/oha-linux-amd64, checked against
# its published SHA-256 (85c6eb98...43d2, https://github.com/hatoo/oha/releases/tag/v1.17.0).
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1
rt=${RUNTIME:-docker}
repo=$(pwd -W 2>/dev/null || pwd)
rustdir=$(cd "${RUST_DIR:-rust}" && (pwd -W 2>/dev/null || pwd))
rust=rust:1-bookworm net=pqca-bench pw=local-test-only here=$rustdir work=$rustdir/target/bench
db=pqca-bench-db vault=pqca-bench-vault srv=pqca-bench-server
levels=${LEVELS:-10 50 100 250 500 1000} seconds=${SECONDS_EACH:-15} repetitions=${REPETITIONS:-3}
out=${OUT:-benchmarks/results-servers.csv}
servers=${*:-fpm frankenphp swoole workerman amphp}
oha=$work/tools/oha-linux-amd64
echo "85c6eb98066b8c8bd513b2dd96fafd8f9863249ea653606bae1ca2e3a75c43d2  $oha" | sha256sum -c --quiet
clean() { "$rt" rm -f $db $vault $srv >/dev/null 2>&1 || true; }
trap 'clean; "$rt" network rm $net >/dev/null 2>&1 || true' EXIT
clean
"$rt" network create $net >/dev/null 2>&1 || true
mkdir -p "$work"/{target,cargo,tls}
. "$rustdir/benchmarks/databases.sh"
(cd "$rustdir" && build bench)

# Workerman and AMPHP, and the autoloader of tests/servers, from tests/servers/composer.lock.
vendor=$work/php-server
if [ ! -f "$vendor/vendor/autoload.php" ]; then
  mkdir -p "$vendor" && cp tests/servers/composer.json tests/servers/composer.lock "$vendor/"
  # Not at /app: the autoload paths (/app/src/, /app/tests/) must stay absolute.
  "$rt" run --rm -v "$vendor:/server" -w /server \
    composer@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b \
    install --no-interaction --no-progress --ignore-platform-reqs -q
fi

image() { # server: the image, with the FFI (and pcntl) extensions added once
  case $1 in
    swoole) base=phpswoole/swoole:6.3-php8.5 ;;
    frankenphp) base=dunglas/frankenphp:1.14.2-php8.6 ;;
    fpm) base=php:8.6-fpm ;;
    *) base=php:8.6-cli ;;
  esac
  local name=pqca-bench-$1
  if ! "$rt" image inspect "$name" >/dev/null 2>&1; then
    "$rt" rm -f "$name-build" >/dev/null 2>&1 || true
    "$rt" run --name "$name-build" --entrypoint sh "$base" -ec '
      apt-get update -qq >/dev/null; apt-get install -y -qq libffi-dev curl procps >/dev/null
      [ '"$1"' = fpm ] && apt-get install -y -qq nginx >/dev/null
      php -m | grep -qx FFI || docker-php-ext-install -j4 ffi >/dev/null
      php -m | grep -qx pcntl || docker-php-ext-install -j4 pcntl >/dev/null' >&2
    "$rt" commit "$name-build" "$name" >/dev/null && "$rt" rm "$name-build" >/dev/null
  fi
  echo "$name"
}

[ -f "$out" ] || echo "server,versions,connections,repetition,per_second,median_ms,p95_ms,p99_ms,non_200,errors,wrong_answers,server_memory_mib" >"$out"
(cd "$rustdir" && start "PostgreSQL 19.0") # the schema, policy pack and test users
for server in $servers; do
  img=$(image "$server")
  for n in $(seq 1 "$repetitions"); do
    "$rt" rm -f $srv >/dev/null 2>&1 || true
    "$rt" run -d --name $srv --network $net --cpus "${SERVER_CPUS:-4}" --entrypoint bash \
      -v "$repo:/app:ro" -v "$work/target:/target:ro" -v "$work/tls:/tls:ro" -v "$vendor/vendor:/server/vendor:ro" \
      -e PQCA_LIBRARY=/target/release/libpqc_agility.so -e PQCA_AUTOLOAD=/server/vendor/autoload.php \
      -e PQCA_TEST_PG_HOST=$db -e PQCA_TEST_PG_PORT=5432 -e PQCA_TEST_PG_CA_FILE=/tls/ca.crt \
      -e PQCA_AMPHP_CONNECTIONS_PER_IP=1000 "$img" /app/benchmarks/servers/serve.sh "$server" >/dev/null
    path=/; [ "$server" = frankenphp ] && path=/frankenphp-worker.php
    url="http://$srv:18110$path?engine"
    client() { "$rt" run --rm --network $net --cpus "${LOAD_CPUS:-2}" -v "$work/tools:/tools:ro" $rust "$@"; }
    if ! client sh -c "for i in \$(seq 1 120); do curl -sf '$url' | grep -q '^ok ' && exit 0; sleep 0.5; done; exit 1"; then
      echo "FAILED: $server did not answer"; "$rt" logs $srv 2>&1 | tail -20; exit 1
    fi
    versions=$("$rt" exec $srv bash /app/benchmarks/servers/versions.sh "$server")
    # Warm-up, not recorded: servers that start workers or open engines on first use get there.
    client /tools/oha-linux-amd64 -c 50 -z 5s --no-tui --output-format json "$url" >/dev/null
    for c in $levels; do
      echo "$server, repetition $n, $c connections" >&2
      json=$(client /tools/oha-linux-amd64 -c "$c" -z "${seconds}s" --no-tui --output-format json "$url")
      mkdir -p "$work/oha" && echo "$json" >"$work/oha/$server-$c-$n.json" # the raw report
      # Answers checked after the load: every page must say "ok" (a library error says "error ...").
      wrong=$(client sh -c "for i in \$(seq 1 50); do curl -s '$url'; echo; done" | grep -cv '^ok \|^$' || true)
      mem=$("$rt" exec $srv sh -c 'ps -eo rss=,comm= | awk '"'"'/php|frankenphp|nginx/ {s += $1} END {printf "%.0f", s / 1024}'"'"'')
      echo "$json" | python -I benchmarks/servers/oha_row.py "$server" "$versions" "$c" "$n" "$wrong" "$mem" | tee -a "$out"
    done
  done
done
