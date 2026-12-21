#!/usr/bin/env bash
# Sends 2000 requests to a server of this folder, 16 at a time, and checks every answer.
# Usage: check.sh <url> <inherited: forked|none> <application-ffi: allowed|refused>
set -euo pipefail
url=$1 inherited=$2 ffi=$3
answers=$(mktemp)
trap 'rm -f "$answers"' EXIT
for _ in $(seq 1 60); do curl -sf -o /dev/null "$url" && break; sleep 0.25; done
seq 2000 | xargs -P 16 -n 50 sh -c 'for _ in "$@"; do curl -s "$0"; done' "$url" >"$answers"
total=$(wc -l <"$answers")
ok=$(grep -c "^ok .* inherited=$inherited application-ffi=$ffi " "$answers" || true)
keys=$(grep -o 'key=[0-9a-f]*' "$answers" | sort -u | wc -l)
workers=$(grep -o 'worker=[^ ]*' "$answers" | sort -u | wc -l)
echo "$total answers, $ok correct, $keys different keys, $workers workers ($(grep -o 'server=.*' "$answers" | sort -u | tr '\n' ' '))"
[ "$total" -ge 2000 ] && [ "$ok" = "$total" ] && [ "$keys" = "$total" ] && [ "$workers" -gt 1 ] || {
  grep -v "^ok .* inherited=$inherited application-ffi=$ffi " "$answers" | sort | uniq -c | sort -rn | cut -c1-300 | head -5
  exit 1
}
