#!/usr/bin/env bash
# Boot a production-like local Uguu server (nginx + PHP-FPM + real install
# layout) on 127.0.0.1:$UGUU_PORT using unprivileged temporary directories.
# Useful for looking at the real served site without Docker.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! php -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("apcu") ? 0 : 1);'; then
    export PHP_INI_SCAN_DIR="$ROOT/tests/php-conf.d"
fi
TMP="${UGUU_TMP:-/tmp/uguu-local-preview}"
PORT="${UGUU_PORT:-8088}"
FPM_PORT="$((PORT + 1000))"
RT="$TMP/uguu"

mkdir -p "$TMP/files/.tmp" "$TMP/files/.wave" "$TMP/db" "$TMP/run"
make -C "$ROOT" -s build-prod >/dev/null
make -C "$ROOT" -s install DESTDIR="$RT" >/dev/null

jq --arg db "$TMP/db/uguu.sq3" --arg files "$TMP/files/" \
   --arg domain "127.0.0.1:$PORT" \
   '.DB_PATH = $db | .FILES_ROOT = $files | .DOMAIN = $domain | .FILE_DOMAIN = ($domain + "/files") | .ANTI_DUPE = false | .RATE_LIMIT_FILES = 20' \
   "$RT/config.json" > "$TMP/config.json"
mv "$TMP/config.json" "$RT/config.json"
php "$RT/bin/migrate.php"

# Local preview has no BUILD_ID; stamp assets so browsers never reuse cached
# CSS/JS from a previous build of this preview layout.
STAMP="local-$(date +%s)"
sed -i -E \
    "s#(/(theme|upload|paste-viewer|uguu)\.min\.js|/(uguu)\.min\.css|/fonts\.css)#\1?v=${STAMP}#g" \
    "$RT"/public/*.html "$RT"/public/*.php

cat > "$TMP/fpm.conf" <<EOF
[global]
pid = $TMP/run/php-fpm.pid
error_log = $TMP/run/fpm.log
daemonize = no
[www]
user = $(whoami)
group = $(id -gn)
listen = 127.0.0.1:$FPM_PORT
pm = dynamic
pm.max_children = 4
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 2
clear_env = no
php_admin_value[upload_tmp_dir] = $TMP/files/.tmp
EOF

sed -e "1i pid $TMP/run/nginx.pid;\nerror_log $TMP/run/nginx-error.log;" \
    -e "/^http {/a\\    access_log $TMP/run/access.log;\n    client_body_temp_path $TMP/run/client_body;\n    fastcgi_temp_path $TMP/run/fastcgi;\n    proxy_temp_path $TMP/run/proxy;\n    uwsgi_temp_path $TMP/run/uwsgi;\n    scgi_temp_path $TMP/run/scgi;" \
    -e '/^user nginx;/d' \
    -e "s|^[[:space:]]*include[[:space:]]*mime.types;|    include       /etc/nginx/mime.types;|" \
    -e "s|include              fastcgi_params;|include              /etc/nginx/fastcgi_params;|" \
    -e "s|listen 8080;|listen 127.0.0.1:$PORT;|" \
    -e "s|root /app/dist/public;|root $RT/public;|" \
    -e "s|alias /var/www/files/;|alias $TMP/files/;|" \
    -e "s|alias /var/www/files/.wave/;|alias $TMP/files/.wave/;|" \
    -e "s|fastcgi_pass         127.0.0.1:9000;|fastcgi_pass         127.0.0.1:$FPM_PORT;|" \
    "$ROOT/docker/nginx.conf" > "$TMP/nginx.conf"
nginx -t -p "$TMP" -c "$TMP/nginx.conf" >/dev/null

php-fpm -y "$TMP/fpm.conf" >"$TMP/run/fpm.out" 2>&1 &
FPM_PID=$!
trap 'kill "$FPM_PID" 2>/dev/null || true' EXIT
echo "Uguu 2.2 running at http://127.0.0.1:$PORT/ (files: $TMP/files, db: $TMP/db/uguu.sq3)"
exec nginx -p "$TMP" -c "$TMP/nginx.conf" -g 'daemon off;'
