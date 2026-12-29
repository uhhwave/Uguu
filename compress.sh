#!/bin/bash
set -euo pipefail
pathTo="$1"
find "$pathTo" -type f \( -name '*.html' -o -name '*.css' -o -name '*.js' \) -print0 |
    while IFS= read -r -d '' file; do
        gzip --best -kf "$file"
    done
