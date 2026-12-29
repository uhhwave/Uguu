#!/bin/bash
set -euo pipefail
shopt -s nullglob
root="$1"
for dir in "$root/build/img" "$root/build/img/grills"; do
    for file in "$dir"/*.png; do
        /usr/bin/pngquant --skip-if-larger --force "$file" --output "$file.tmp" || continue
        mv -f "$file.tmp" "$file"
    done
done
