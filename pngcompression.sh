#!/bin/bash
set -euo pipefail
shopt -s nullglob
root="$1"
pngquant="${PNGQUANT:-/usr/bin/pngquant}"
if [ ! -x "$pngquant" ]; then
    exit 0
fi
for dir in "$root/build/img" "$root/build/img/grills"; do
    for file in "$dir"/*.png; do
        "$pngquant" --skip-if-larger --force "$file" --output "$file.tmp" || continue
        mv -f "$file.tmp" "$file"
    done
done
