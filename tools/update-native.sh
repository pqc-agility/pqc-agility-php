#!/usr/bin/env bash
# Points native.json at a release of the Rust core, after verifying each archive's signed build
# provenance. Usage: tools/update-native.sh v0.1.0-beta.2   (needs the gh command)
set -euo pipefail
release=$1
repo=pqc-agility/pqc-agility-rust
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$work"
gh release download "$release" -R "$repo" -p 'pqc-agility-c-*.tar.gz'
{
  printf '{\n    "release": "%s",\n    "sha256": {\n' "$release"
  separator=
  for platform in aarch64-linux-gnu aarch64-linux-musl aarch64-macos \
    x86_64-linux-gnu x86_64-linux-musl x86_64-macos x86_64-windows; do
    file="pqc-agility-c-${release#v}-$platform.tar.gz"
    gh attestation verify "$file" -R "$repo" --source-ref "refs/tags/$release" >&2
    printf '%b        "%s": "%s"' "$separator" "$platform" "$(sha256sum "$file" | cut -d' ' -f1)"
    separator=',\n'
  done
  printf '\n    }\n}\n'
} >native.json
mv native.json "$root/native.json"
cat "$root/native.json"
