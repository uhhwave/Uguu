#!/usr/bin/env bash
# Headless Chromium smoke test against nginx + PHP-FPM.
# Verifies per-page JS bundles execute under strict CSP with no console errors,
# theme/mascot init on all pages, and paste viewer highlighting.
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
CDP_PID=""

cleanup() {
    [ -n "$NGINX_PID" ] && kill "$NGINX_PID" 2>/dev/null || true
    [ -n "$FPM_PID" ] && kill "$FPM_PID" 2>/dev/null || true
    [ -n "$CDP_PID" ] && kill "$CDP_PID" 2>/dev/null || true
    [ -n "$NGINX_PID" ] && wait "$NGINX_PID" 2>/dev/null || true
    [ -n "$FPM_PID" ] && wait "$FPM_PID" 2>/dev/null || true
    [ -n "$CDP_PID" ] && wait "$CDP_PID" 2>/dev/null || true
    rm -rf "$TMP"
}
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

CHROME_FLAGS=(--headless --no-sandbox --disable-gpu --disable-dev-shm-usage --virtual-time-budget=2500)

make -C "$ROOT" build-prod >/dev/null
make -C "$ROOT" install DESTDIR="$RT" >/dev/null
mkdir -p "$TMP/files/.tmp" "$TMP/files/.wave" "$TMP/db" "$TMP/run"

jq --arg db "$TMP/db/uguu.sq3" --arg files "$TMP/files/" \
   '.DB_PATH = $db | .FILES_ROOT = $files | .DOMAIN = "127.0.0.1" | .FILE_DOMAIN = "127.0.0.1/files" | .ANTI_DUPE = false' \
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
nginx -t -p "$TMP" -c "$TMP/nginx.conf" >/dev/null 2>&1 || fail "nginx -t failed"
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

render() {
    chromium "${CHROME_FLAGS[@]}" --enable-logging=stderr --log-level=0 \
        --dump-dom "$1" >"$TMP/dom.html" 2>"$TMP/chrome.log" || fail "chromium failed on $1"
    if grep -qiE 'Uncaught|SyntaxError|ReferenceError|TypeError|Refused to (load|execute)' "$TMP/chrome.log"; then
        echo "--- chrome log ---" >&2
        grep -iE 'Uncaught|SyntaxError|ReferenceError|TypeError|Refused to' "$TMP/chrome.log" >&2
        fail "JS/CSP error on $1"
    fi
}

echo "== 1. index, faq, api, 404 =="
for page in index.html faq.html api.html 404.html; do
    render "$BASE/$page"
    grep -q 'class="js"' "$TMP/dom.html" || fail "theme.js did not run on $page"
    grep -q 'data-theme=' "$TMP/dom.html" || fail "no data-theme on $page"
done
render "$BASE/"
grep -q 'id="upload-form"' "$TMP/dom.html" || fail "missing upload form"
grep -q 'id="paste-editor"' "$TMP/dom.html" || fail "missing paste editor"

echo "== 1b. catboy-gated paste mode (real click via CDP) =="
CDP_PORT="$(php -r 'echo 19200 + random_int(0, 20000);')"
chromium --headless --no-sandbox --disable-gpu --disable-dev-shm-usage \
    --remote-debugging-port="$CDP_PORT" --remote-allow-origins='*' \
    --user-data-dir="$TMP/chrome-cdp" "$BASE/index.html" >"$TMP/cdp-chrome.log" 2>&1 &
CDP_PID=$!
for _ in $(seq 1 40); do
    curl -fsS "http://127.0.0.1:$CDP_PORT/json/version" >/dev/null 2>&1 && break
    sleep 0.1
done
WS=""
for _ in $(seq 1 40); do
    WS="$(curl -fsS "http://127.0.0.1:$CDP_PORT/json/list" | jq -r '[.[] | select(.type=="page")][0].webSocketDebuggerUrl // empty' || true)"
    [ -n "$WS" ] && break
    sleep 0.1
done
[ -n "$WS" ] || fail "CDP page target failed"
for _ in $(seq 1 60); do
    [ "$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" 'window.location.pathname === "/index.html" && document.readyState === "complete"')" = 'true' ] && break
    sleep 0.1
done
CDP_URL="$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" 'window.location.href')"
echo "$CDP_URL" | grep -q '/index.html' || fail "CDP tab on wrong URL: $CDP_URL"
BEFORE="$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" '({
    mascot: !!document.getElementById("mascot-button"),
    advertisedToggle: !!document.getElementById("paste-mode-toggle"),
    hidden: document.getElementById("paste-editor").hidden,
    expirySelect: !!document.getElementById("upload-expiry")
})')"
[ "$(jq -r '.mascot' <<<"$BEFORE")" = "true" ] || fail "mascot button missing"
[ "$(jq -r '.advertisedToggle' <<<"$BEFORE")" = "false" ] || fail "paste mode still advertised"
[ "$(jq -r '.hidden' <<<"$BEFORE")" = "true" ] || fail "paste editor not hidden by default"
[ "$(jq -r '.expirySelect' <<<"$BEFORE")" = "true" ] || fail "expiry selector missing"
MASCOT_LOADED="$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" '(() => { const img = document.querySelector("#mascot-button .mascot"); return !!img && img.complete && img.naturalWidth > 0; })()')"
[ "$MASCOT_LOADED" = "true" ] || fail "catboy mascot image did not load in install layout"
OPENED="$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" 'document.getElementById("mascot-button").click(); document.getElementById("paste-editor").hidden')"
[ "$OPENED" = "false" ] || fail "clicking catboy did not reveal paste mode"
CLOSED="$(bun "$ROOT/tests/cdp-eval.mjs" "$WS" 'document.getElementById("mascot-button").click(); document.getElementById("paste-editor").hidden')"
[ "$CLOSED" = "true" ] || fail "clicking catboy again did not hide paste mode"
kill "$CDP_PID" 2>/dev/null || true
wait "$CDP_PID" 2>/dev/null || true
CDP_PID=""

echo "== 2. paste viewer =="
printf 'function hello() { return "uguu"; }\n' > "$TMP/sample.txt"
UP="$(curl -sS -X POST -F "files[]=@$TMP/sample.txt;filename=sample.js;type=text/javascript" "$BASE/upload.php")"
FN="$(jq -r '.files[0].filename' <<<"$UP")"
[ -n "$FN" ] && [ "$FN" != "null" ] || fail "paste fixture upload failed: $UP"
render "$BASE/paste.php?f=$FN"
grep -q 'class="js"' "$TMP/dom.html" || fail "theme.js did not run on paste viewer"
grep -q 'hljs-' "$TMP/dom.html" || fail "paste-viewer.js did not highlight code"
grep -q 'hello' "$TMP/dom.html" || fail "paste content missing"

echo "== 3. delete confirmation and admin login =="
TOKEN="$(jq -r '.files[0].delete.token' <<<"$UP")"
render "$BASE/delete.php?token=$TOKEN"
grep -q 'Delete this file?' "$TMP/dom.html" || fail "delete confirmation missing"

# FPM has clear_env=no; restart it with the test admin password for this check.
kill "$FPM_PID" 2>/dev/null || true
wait "$FPM_PID" 2>/dev/null || true
UGUU_ADMIN_PASSWORD="$(php -r 'echo str_repeat("a", 24);')" php-fpm -y "$TMP/fpm.conf" >"$TMP/run/fpm.out" 2>&1 &
FPM_PID=$!
sleep 0.3
render "$BASE/admin.php"
grep -q 'Admin Password' "$TMP/dom.html" || fail "admin login form missing"

# Establish the session and CSRF in curl's own cookie jar.
LOGIN_PAGE="$(curl -sS -c "$TMP/cookies.txt" "$BASE/admin.php")"
CSRF="$(grep -o 'name="csrf" value="[^"]*"' <<<"$LOGIN_PAGE" | head -1 | sed 's/.*value="\([^"]*\)"/\1/')"
[ -n "$CSRF" ] || fail "admin CSRF missing"
LOGIN="$(curl -sS -b "$TMP/cookies.txt" -c "$TMP/cookies.txt" -X POST \
    -d "action=login&csrf=$CSRF&password=$(php -r 'echo str_repeat("a", 24);')" \
    "$BASE/admin.php")"
if ! grep -qi 'uguu_admin' "$TMP/cookies.txt"; then
    echo "--- cookies ---" >&2; cat "$TMP/cookies.txt" >&2
    echo "--- login response ---" >&2; head -c 400 <<<"$LOGIN" >&2
    fail "admin login did not set session"
fi
# Verify authenticated dashboard HTML directly (JS CSP uses a per-request nonce).
DASH="$(curl -sS -b "$TMP/cookies.txt" "$BASE/admin.php")"
grep -q 'data-file-row' <<<"$DASH" || fail "admin dashboard did not render file table"
ADMIN_H="$(curl -sSI -b "$TMP/cookies.txt" "$BASE/admin.php")"
if ! grep -qi "content-security-policy: default-src 'none'; script-src 'self' 'nonce-" <<<"$ADMIN_H"; then
    echo "--- admin headers ---" >&2; echo "$ADMIN_H" >&2
    fail "admin nonce CSP missing"
fi

echo "ALL BROWSER SMOKE CHECKS PASSED"
