#!/usr/bin/env bash
# Real nginx + PHP-FPM smoke test verifying the deployed security surface:
# /files/ opaque downloads, dotfile/chunk blocking, no PHP execution,
# CSP on pages/PHP endpoints, missing.php 404, /wave/files disposition.
# No root required.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! php -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("apcu") ? 0 : 1);'; then
    export PHP_INI_SCAN_DIR="$ROOT/tests/php-conf.d"
fi
TMP="$(mktemp -d)"
RT="$TMP/uguu"
NGINX_PORT="$(php -r 'echo 19000 + random_int(0, 20000);')"
FPM_PORT="$(php -r 'echo 19000 + random_int(0, 20000);')"
BASE="http://127.0.0.1:$NGINX_PORT"
NGINX_PID=""
FPM_PID=""

cleanup() {
    [ -n "$NGINX_PID" ] && kill "$NGINX_PID" 2>/dev/null || true
    [ -n "$FPM_PID" ] && kill "$FPM_PID" 2>/dev/null || true
    [ -n "$NGINX_PID" ] && wait "$NGINX_PID" 2>/dev/null || true
    [ -n "$FPM_PID" ] && wait "$FPM_PID" 2>/dev/null || true
    rm -rf "$TMP"
}
trap cleanup EXIT

fail() {
    echo "FAIL: $*" >&2
    echo "--- nginx error log ---" >&2
    tail -20 "$TMP/run/nginx-error.log" 2>/dev/null >&2 || true
    echo "--- fpm log ---" >&2
    tail -20 "$TMP/run/fpm.log" "$TMP/run/fpm.out" 2>/dev/null >&2 || true
    exit 1
}

echo "== building install layout =="
make -C "$ROOT" build-prod >/dev/null
make -C "$ROOT" install DESTDIR="$RT" >/dev/null
mkdir -p "$TMP/files/.tmp" "$TMP/files/.wave" "$TMP/db" "$TMP/run"
printf 'permanent text' > "$TMP/files/.wave/test.txt"
printf '<script>alert(1)</script>' > "$TMP/files/.wave/evil.html"

jq --arg db "$TMP/db/uguu.sq3" --arg files "$TMP/files/" \
   '.DB_PATH = $db | .FILES_ROOT = $files | .DOMAIN = "127.0.0.1" | .FILE_DOMAIN = "127.0.0.1/files" | .ANTI_DUPE = false | .RATE_LIMIT_FILES = 5' \
   "$RT/config.json" > "$TMP/config.json"
mv "$TMP/config.json" "$RT/config.json"
php "$RT/bin/migrate.php"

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
    -e "s|listen 8080;|listen $NGINX_PORT;|" \
    -e "s|root /app/dist/public;|root $RT/public;|" \
    -e "s|alias /var/www/files/;|alias $TMP/files/;|" \
    -e "s|alias /var/www/files/.wave/;|alias $TMP/files/.wave/;|" \
    -e "s|fastcgi_pass         127.0.0.1:9000;|fastcgi_pass         127.0.0.1:$FPM_PORT;|" \
    "$ROOT/docker/nginx.conf" > "$TMP/nginx.conf"
nginx -t -p "$TMP" -c "$TMP/nginx.conf" || fail "nginx -t failed"

php-fpm -y "$TMP/fpm.conf" >"$TMP/run/fpm.out" 2>&1 &
FPM_PID=$!
nginx -p "$TMP" -c "$TMP/nginx.conf" -g 'daemon off;' >"$TMP/run/nginx.out" 2>&1 &
NGINX_PID=$!
for _ in $(seq 1 50); do
    curl -fsS "$BASE/index.html" >/dev/null 2>&1 && break
    sleep 0.1
done
for _ in $(seq 1 50); do
    [ "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/healthz" 2>/dev/null || true)" = "200" ] && break
    sleep 0.1
done

echo "== 1. page CSP and headers =="
H="$(curl -sSI "$BASE/")"
grep -qi "content-security-policy: default-src 'self'; script-src 'self'" <<<"$H" || fail "page CSP: $H"
grep -qi 'x-content-type-options: nosniff' <<<"$H" || fail "nosniff: $H"
[ "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/admin")" = "404" ] || fail "/admin should 404"

echo "== 2. upload through nginx + FPM and download hardening =="
UP="$(curl -sS -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' "$BASE/upload.php")"
if ! FN="$(jq -r '.files[0].filename' <<<"$UP" 2>/dev/null)" || [ -z "$FN" ] || [ "$FN" = "null" ]; then
    echo "--- upload response ---" >&2
    echo "$UP" >&2
    fail "upload failed"
fi
DH="$(curl -sSI "$BASE/files/$FN")"
grep -qi 'content-type: application/octet-stream' <<<"$DH" || fail "opaque type: $DH"
grep -qi 'content-disposition: attachment' <<<"$DH" || fail "attachment: $DH"
grep -qi 'content-security-policy: sandbox allow-downloads' <<<"$DH" || fail "sandbox CSP: $DH"
grep -qi 'x-frame-options: DENY' <<<"$DH" || fail "frame DENY: $DH"
grep -qi 'cache-control: no-store' <<<"$DH" || fail "no-store: $DH"
grep -qi 'strict-transport-security' <<<"$DH" || fail "HSTS: $DH"
LEN="$(grep -i '^content-length:' <<<"$DH" | tr -d '\r' | awk '{print $2}')"
[ "$LEN" = "$(stat -c %s "$TMP/files/$FN")" ] || fail "Content-Length mismatch: $LEN"

echo "== 3. dotfiles, PHP uploads and missing files =="
mkdir -p "$TMP/files/.chunks/secret0123456789"
echo hidden > "$TMP/files/.chunks/secret0123456789/0.part"
[ "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/files/.chunks/secret0123456789/0.part")" = "404" ] || fail "chunk dir exposed"
printf '<?php echo "EXECUTED";' > "$TMP/files/evil.php"
PHP_BODY="$(curl -sS "$BASE/files/evil.php")"
[ "$PHP_BODY" = '<?php echo "EXECUTED";' ] || fail "uploaded PHP was executed: $PHP_BODY"
PH="$(curl -sSI "$BASE/files/evil.php")"
grep -qi 'content-disposition: attachment' <<<"$PH" || fail "php download disposition: $PH"
MISS="$(curl -si "$BASE/files/nonexistent123")"
grep -q 'no longer available' <<<"$MISS" || fail "missing.php not served: $MISS"

echo "== 3b. PHP endpoints emit their own strict CSP (no duplicate nginx CSP) =="
sqlite3 "$TMP/db/uguu.sq3" "DELETE FROM ratelimit;"
printf 'plain paste fixture\n' > "$TMP/paste.txt"
PASTE="$(curl -sS -X POST -F 'files[]=@'"$TMP"'/paste.txt;filename=config.txt;type=text/plain' "$BASE/upload.php")"
PFN="$(jq -r '.files[0].filename' <<<"$PASTE")"
[ -n "$PFN" ] && [ "$PFN" != "null" ] || fail "paste upload failed: $PASTE"
PCSP="$(curl -sSI "$BASE/paste.php?f=$PFN" | grep -ci '^content-security-policy:')"
[ "$PCSP" -eq 1 ] || fail "expected exactly one CSP header on paste.php, got $PCSP"
PH2="$(curl -sSI "$BASE/paste.php?f=$PFN")"
grep -qi "default-src 'none'; script-src 'self'" <<<"$PH2" || fail "paste.php strict CSP missing: $PH2"
MCSP="$(curl -sSI "$BASE/files/missing12345" | grep -ci '^content-security-policy:')"
[ "$MCSP" -eq 1 ] || fail "expected exactly one CSP header on missing.php, got $MCSP"

echo "== 4. permanent /wave/files disposition =="
WH="$(curl -sSI "$BASE/wave/files/test.txt")"
grep -qi 'content-disposition: inline' <<<"$WH" || fail "wave txt inline: $WH"
EH="$(curl -sSI "$BASE/wave/files/evil.html")"
grep -qi 'content-disposition: attachment' <<<"$EH" || fail "wave html attachment: $EH"

echo "== 5. cross-origin upload is rejected =="
XO="$(curl -sS -o /dev/null -w '%{http_code}' -H 'Origin: https://evil.example' -X POST -F 'files[]=@src/Benchmarks/file.jpg' "$BASE/upload.php")"
[ "$XO" = "403" ] || fail "expected 403 cross-origin, got $XO"

echo "== 6. clean operational URLs =="
HEALTH="$(curl -sS -w '\n%{http_code}' "$BASE/healthz")"
grep -q '"status":"ok"' <<<"$HEALTH" || fail "healthz failed: $HEALTH"
grep -q '^200$' <<<"$HEALTH" || fail "healthz status: $HEALTH"
METRICS="$(curl -sS -w '\n%{http_code}' "$BASE/metrics")"
grep -q '^uguu_files_total ' <<<"$METRICS" || fail "metrics failed: $METRICS"
grep -q '^200$' <<<"$METRICS" || fail "metrics status: $METRICS"

echo "ALL NGINX/FPM SECURITY CHECKS PASSED"
