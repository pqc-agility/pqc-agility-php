#!/usr/bin/env bash
# Runs this package under Valgrind memcheck with PostgreSQL 19 over TLS: the handle tests (clones,
# use after close, forks), the engine and database tests, and two seconds of the benchmark with 2
# forked workers (each checked). Fails on any invalid read or write, use of freed memory, bad free, or
# definite leak in the library (rust/benchmarks/valgrind_check.py). Slow: about 15 minutes.
# Usage: benchmarks/memcheck.sh   (RUNTIME=nerdctl, RUST_DIR=path as for benchmarks/run.sh)
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1
rt=${RUNTIME:-docker}
repo=$(pwd -W 2>/dev/null || pwd)
rustdir=$(cd "${RUST_DIR:-rust}" && (pwd -W 2>/dev/null || pwd))
rust=rust:1-bookworm net=pqca-bench pw=local-test-only here=$rustdir work=$rustdir/target/bench
db=pqca-bench-db vault=pqca-bench-vault image=pqca-bench-php-valgrind
clean() { "$rt" rm -f $db $vault >/dev/null 2>&1 || true; }
trap 'clean; "$rt" network rm $net >/dev/null 2>&1 || true' EXIT
clean
"$rt" network create $net >/dev/null 2>&1 || true
mkdir -p "$work"/{target,cargo,tls,memcheck}
. "$rustdir/benchmarks/databases.sh"
(cd "$rustdir" && build bench)
if ! "$rt" image inspect $image >/dev/null 2>&1; then
  "$rt" image inspect pqca-bench-php >/dev/null 2>&1 || { echo "run benchmarks/run.sh once first (it builds pqca-bench-php)"; exit 1; }
  "$rt" rm -f $image-build >/dev/null 2>&1 || true
  "$rt" run --name $image-build pqca-bench-php sh -ec '
    apt-get update -qq >/dev/null && apt-get install -y -qq valgrind libonig-dev >/dev/null
    docker-php-ext-install -j4 posix mbstring >/dev/null' >&2
  "$rt" commit $image-build $image >/dev/null && "$rt" rm $image-build >/dev/null
fi
(cd "$rustdir" && start "PostgreSQL 19.0"; declare -p settings) > "$work/settings.sh"
. <(grep '^declare' "$work/settings.sh")
rm -f "$work"/memcheck/php-*.log
vg="valgrind --error-exitcode=0 --leak-check=full --show-possibly-lost=no --num-callers=30"
"$rt" run --rm --network $net -v "$work/target:/target:ro" -v "$work/tls:/tls:ro" -v "$work/memcheck:/out" \
  -v "$repo:/app:ro" -w /app -e PQCA_LIBRARY=/target/release/libpqc_agility.so -e USE_ZEND_ALLOC=0 -e ZEND_DONT_UNLOAD_MODULES=1 \
  -e PQCA_TEST_PG_HOST=$db -e PQCA_TEST_PG_PORT=5432 -e PQCA_TEST_PG_CA_FILE=/tls/ca.crt -e PQCA_RUST_DIR=/rust \
  -v "$rustdir:/rust:ro" "${settings[@]}" -e PQCA_DB_POOL_MAX=1 $image sh -c "
    cp -r /app /tmp/app && cd /tmp/app
    for t in HandlesTest EngineTest BindingTest; do
      $vg --log-file=/out/php-\$t.log php vendor/bin/phpunit tests/\$t.php 2>&1 | tail -2
    done
    $vg --trace-children=yes --log-file=/out/php-bench-%p.log php benchmarks/bench.php 'PostgreSQL 19.0' 2 1 2 | cut -d, -f3-5,7"
python -I "$rustdir/benchmarks/valgrind_check.py" "$work"/memcheck/php-*.log
