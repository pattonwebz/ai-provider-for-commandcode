#!/usr/bin/env bash
# Build an installable plugin zip: build/ai-provider-for-commandcode[-<label>].zip
# Usage: bin/build.sh [label]
set -euo pipefail

slug=ai-provider-for-commandcode
label="${1:-}"
root="$(cd "$(dirname "$0")/.." && pwd)"
build="$root/build"
zip_name="$slug${label:+-$label}.zip"

rm -rf "$build"
mkdir -p "$build/stage/$slug"
rsync -a --exclude-from="$root/.distignore" "$root/" "$build/stage/$slug/"

test -f "$build/stage/$slug/plugin.php"
test -f "$build/stage/$slug/src/autoload.php"

(cd "$build/stage" && zip -qr "$build/$zip_name" "$slug")
echo "$build/$zip_name"
