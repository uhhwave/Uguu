#!/usr/bin/env bash
# End-to-end HTTP smoke test against a real built install layout.
# No root required: uses PHP's built-in server + curl + jq + sqlite3.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! php -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("apcu") ? 0 : 1);'; then
    export PHP_INI_SCAN_DIR="$ROOT/tests/php-conf.d"
fi
TMP="$(mktemp -d)"
RT="$TMP/uguu"
PORT="$(php -r 'echo 18000 + random_int(0, 20000);')"
BASE="http://127.0.0.1:$PORT"
PID=""

cleanup() {
    if [ -n "$PID" ]; then kill "$PID" 2>/dev/null || true; wait "$PID" 2>/dev/null || true; fi
    rm -rf "$TMP"
}
trap cleanup EXIT

echo "== building install layout =="
make -C "$ROOT" build-prod >/dev/null
make -C "$ROOT" install DESTDIR="$RT" >/dev/null

mkdir -p "$TMP/files" "$TMP/db"
jq --arg db "$TMP/db/uguu.sq3" --arg files "$TMP/files/" \
   '.DB_PATH = $db | .FILES_ROOT = $files | .DOMAIN = "127.0.0.1" | .FILE_DOMAIN = "127.0.0.1/files" | .ANTI_DUPE = false | .RATE_LIMIT_FILES = 5 | .expireTime = 14 | .expireTimeUnit = "days"' \
   "$RT/config.json" > "$TMP/config.json"
mv "$TMP/config.json" "$RT/config.json"

php "$RT/bin/migrate.php"
UGUU_ADMIN_PASSWORD="$(php -r 'echo str_repeat("b", 24);')" php -S "127.0.0.1:$PORT" -t "$RT/public" >"$TMP/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 40); do
    curl -fsS "$BASE/index.html" >/dev/null 2>&1 && break
    sleep 0.1
done

fail() { echo "FAIL: $*" >&2; exit 1; }

echo "== 1. normal upload + delete token =="
UP="$(curl -sS -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' "$BASE/upload.php")"
URL="$(jq -r '.files[0].url' <<<"$UP")"
FN="$(jq -r '.files[0].filename' <<<"$UP")"
TOKEN="$(jq -r '.files[0].delete.token' <<<"$UP")"
EXPIRES="$(jq -r '.files[0].expires_at' <<<"$UP")"
[ -n "$URL" ] && [ "$URL" != "null" ] || fail "no URL: $UP"
[ -n "$TOKEN" ] && [ "$TOKEN" != "null" ] || fail "no delete token: $UP"
[ "$EXPIRES" -gt "$(date +%s)" ] || fail "bad expires_at: $EXPIRES"
[ -f "$TMP/files/$FN" ] || fail "file not stored"
HEADERS="$(curl -sSI "$BASE/upload.php")"
grep -qi 'x-content-type-options: nosniff' <<<"$HEADERS" || fail "missing nosniff"
grep -qi 'content-security-policy' <<<"$HEADERS" || fail "missing CSP"

echo "== 2. delete confirmation + delete =="
CONF_PAGE="$(curl -sS "$BASE/delete.php?token=$TOKEN")"
grep -q 'Delete this file?' <<<"$CONF_PAGE" || fail "no confirmation page"
[ -f "$TMP/files/$FN" ] || fail "confirmation deleted the file"
DEL="$(curl -sS -X POST -d "token=$TOKEN" "$BASE/delete.php")"
[ "$(jq -r '.success' <<<"$DEL")" = "true" ] || fail "delete failed: $DEL"
[ ! -f "$TMP/files/$FN" ] || fail "file still on disk"
[ "$(sqlite3 "$TMP/db/uguu.sq3" "SELECT COUNT(*) FROM files WHERE filename='$FN'")" = "0" ] || fail "DB row remains"
[ "$(sqlite3 "$TMP/db/uguu.sq3" "SELECT COUNT(*) FROM uguu_deletes WHERE filename='$FN'")" = "0" ] || fail "token remains"

echo "== 3. output format consistency on error =="
ERR="$(curl -sS -w '\n%{http_code}\n%{content_type}' -X POST -F 'files[]=@src/Classes/Config.php;type=application/x-httpd-php' "$BASE/upload.php?output=text")"
grep -q '^415$' <<<"$ERR" || fail "expected 415: $ERR"
grep -qi 'text/plain' <<<"$ERR" || fail "expected text/plain error, got: $ERR"
grep -q '^ERROR:' <<<"$ERR" || fail "expected text error body: $ERR"

echo "== 4. csv output includes expires_at =="
CSV="$(curl -sS -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' "$BASE/upload.php?output=csv")"
grep -q '"expires_at"' <<<"$CSV" || fail "csv missing expires_at: $CSV"

echo "== 5. chunked upload + resume =="
ID="$(php -r 'echo bin2hex(random_bytes(12));')"
DATA1="chunk-one-content"
DATA2="chunk-two-content"
printf '%s' "$DATA1" > "$TMP/c0"
printf '%s' "$DATA2" > "$TMP/c1"
TOTAL=$((${#DATA1} + ${#DATA2}))
C0="$(curl -sS -X POST -F "uguu_chunk={\"id\":\"$ID\",\"index\":0,\"total\":2,\"name\":\"chunked.txt\",\"type\":\"text/plain\",\"size\":$TOTAL}" -F "files[]=@$TMP/c0" "$BASE/upload.php")"
[ "$(jq -r '.success' <<<"$C0")" = "true" ] || fail "chunk 0 failed: $C0"
C0_RETRY="$(curl -sS -X POST -F "uguu_chunk={\"id\":\"$ID\",\"index\":0,\"total\":2,\"name\":\"chunked.txt\",\"type\":\"text/plain\",\"size\":$TOTAL}" -F "files[]=@$TMP/c0" "$BASE/upload.php")"
[ "$(jq -r '.success' <<<"$C0_RETRY")" = "true" ] || fail "chunk 0 retry failed: $C0_RETRY"
C1="$(curl -sS -X POST -F "uguu_chunk={\"id\":\"$ID\",\"index\":1,\"total\":2,\"name\":\"chunked.txt\",\"type\":\"text/plain\",\"size\":$TOTAL}" -F "files[]=@$TMP/c1" "$BASE/upload.php")"
CFN="$(jq -r '.files[0].filename' <<<"$C1")"
[ -n "$CFN" ] && [ "$CFN" != "null" ] || fail "final chunk failed: $C1"
[ "$(cat "$TMP/files/$CFN")" = "$DATA1$DATA2" ] || fail "assembled content mismatch"
C1_RETRY="$(curl -sS -X POST -F "uguu_chunk={\"id\":\"$ID\",\"index\":1,\"total\":2,\"name\":\"chunked.txt\",\"type\":\"text/plain\",\"size\":$TOTAL}" -F "files[]=@$TMP/c1" "$BASE/upload.php")"
[ "$(jq -r '.files[0].filename' <<<"$C1_RETRY")" = "$CFN" ] || fail "final chunk replay not idempotent: $C1_RETRY"

echo "== 6. paste viewer + strict CSP =="
PASTE="$(curl -sS -w '\n%{http_code}' "$BASE/paste.php?f=$CFN")"
grep -q '^200$' <<<"$PASTE" || fail "paste viewer failed: $PASTE"
grep -q 'chunk-one-contentchunk-two-content' <<<"$PASTE" || fail "paste content missing"
PH="$(curl -sSI "$BASE/paste.php?f=$CFN")"
grep -qi "content-security-policy: default-src 'none'; script-src 'self'" <<<"$PH" || fail "weak paste CSP: $PH"
MISSING="$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/paste.php?f=doesnotexist")"
[ "$MISSING" = "404" ] || fail "missing paste should be 404"

echo "== 7. rate limit (5 files / 60s) =="
sqlite3 "$TMP/db/uguu.sq3" "DELETE FROM ratelimit;"
for i in 1 2 3 4 5; do
    curl -fsS -X POST -F "files[]=@$TMP/c0;filename=f$i.txt" "$BASE/upload.php" >/dev/null
done
LIMITED="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -F "files[]=@$TMP/c0;filename=f6.txt" "$BASE/upload.php")"
[ "$LIMITED" = "429" ] || fail "expected 429 on 6th request, got $LIMITED"

echo "== 8. expiry worker cleans expired file + metadata + chunk dirs =="
OLDDATE=$(($(date +%s) - 20 * 86400))
printf 'old' > "$TMP/files/expired.txt"
sqlite3 "$TMP/db/uguu.sq3" "INSERT INTO files (hash, originalname, filename, size, date, ip) VALUES ('h','expired.txt','expired.txt',3,$OLDDATE,NULL);"
sqlite3 "$TMP/db/uguu.sq3" "INSERT INTO uguu_admin_uploads (filename, uploaded_at, size) VALUES ('expired.txt',$OLDDATE,3);"
sqlite3 "$TMP/db/uguu.sq3" "INSERT INTO uguu_deletes (token, filename, created) VALUES ('tok','expired.txt',$OLDDATE);"
mkdir -p "$TMP/files/.chunks/abandoned0123456789"
touch -d '3 days ago' "$TMP/files/.chunks/abandoned0123456789"
php "$RT/bin/expire.php"
[ ! -f "$TMP/files/expired.txt" ] || fail "expired file still present"
[ "$(sqlite3 "$TMP/db/uguu.sq3" "SELECT COUNT(*) FROM files WHERE filename='expired.txt'")" = "0" ] || fail "expired row remains"
[ "$(sqlite3 "$TMP/db/uguu.sq3" "SELECT COUNT(*) FROM uguu_admin_uploads WHERE filename='expired.txt'")" = "0" ] || fail "metadata remains"
[ "$(sqlite3 "$TMP/db/uguu.sq3" "SELECT COUNT(*) FROM uguu_deletes WHERE filename='expired.txt'")" = "0" ] || fail "token remains"
[ ! -d "$TMP/files/.chunks/abandoned0123456789" ] || fail "abandoned chunk dir remains"

echo "== 9. built HTML pages and versioned assets =="
for page in index.html faq.html api.html 404.html; do
    curl -fsS "$BASE/$page" >/dev/null || fail "missing $page"
done
curl -fsS "$BASE/theme.min.js" >/dev/null || fail "missing theme.min.js"
curl -fsS "$BASE/upload.min.js" >/dev/null || fail "missing upload.min.js"
curl -fsS "$BASE/paste-viewer.min.js" >/dev/null || fail "missing paste-viewer.min.js"
curl -fsS "$BASE/uguu.min.css" >/dev/null || fail "missing uguu.min.css"

echo "== 10. per-upload expiry and cap =="
sqlite3 "$TMP/db/uguu.sq3" "DELETE FROM ratelimit;"
NOW="$(date +%s)"
EXP="$(curl -sS -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' -F 'expire=1h' "$BASE/upload.php")"
EXPIRES="$(jq -r '.files[0].expires_at' <<<"$EXP")"
[ "$EXPIRES" -ge "$((NOW + 3590))" ] && [ "$EXPIRES" -le "$((NOW + 3610))" ] \
    || fail "1h expiry not honoured: $EXP"
TOO_LONG="$(curl -sS -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' -F 'expire=999d' "$BASE/upload.php")"
CAPPED="$(jq -r '.files[0].expires_at' <<<"$TOO_LONG")"
[ "$CAPPED" -ge "$((NOW + 14 * 86400 - 10))" ] && [ "$CAPPED" -le "$((NOW + 14 * 86400 + 10))" ] \
    || fail "999d expiry was not capped to 14 days: $TOO_LONG"
BAD_EXPIRE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -F 'files[]=@src/Benchmarks/file.jpg;type=image/jpeg' -F 'expire=lol' "$BASE/upload.php")"
[ "$BAD_EXPIRE" = "400" ] || fail "expected 400 for invalid expiry, got $BAD_EXPIRE"

echo "== 11. healthz and Prometheus metrics =="
HEALTH="$(curl -sS -w '\n%{http_code}' "$BASE/healthz.php")"
grep -q '"status":"ok"' <<<"$HEALTH" || fail "unhealthy: $HEALTH"
grep -q '^200$' <<<"$HEALTH" || fail "expected 200 healthz: $HEALTH"
METRICS="$(curl -sS "$BASE/metrics.php")"
grep -q '^uguu_files_total ' <<<"$METRICS" || fail "missing files metric: $METRICS"
grep -q '^uguu_build_info{version="2.2.0"} 1$' <<<"$METRICS" || fail "missing build info: $METRICS"

echo "== 12. admin settings panel =="
ADMIN_PAGE="$(curl -sS -c "$TMP/admin.cookies" "$BASE/admin.php")"
CSRF="$(grep -o 'name="csrf" value="[^"]*"' <<<"$ADMIN_PAGE" | head -1 | sed 's/.*value="\([^"]*\)"/\1/')"
[ -n "$CSRF" ] || fail "admin CSRF missing"
curl -fsS -b "$TMP/admin.cookies" -c "$TMP/admin.cookies" -X POST \
    -d "action=login&csrf=$CSRF&password=$(php -r 'echo str_repeat("b", 24);')" \
    "$BASE/admin.php" >/dev/null
SETTINGS="$(curl -sS -b "$TMP/admin.cookies" "$BASE/admin.php?tab=settings")"
grep -q 'name="settings\[subTitle\]"' <<<"$SETTINGS" || fail "settings form missing"
SETTINGS_CSRF="$(grep -o 'name="csrf" value="[^"]*"' <<<"$SETTINGS" | head -1 | sed 's/.*value="\([^"]*\)"/\1/')"
curl -fsS -b "$TMP/admin.cookies" -X POST \
    --data-urlencode "action=save_settings" \
    --data-urlencode "csrf=$SETTINGS_CSRF" \
    --data-urlencode "settings[subTitle]=fork testing" \
    --data-urlencode "settings[expireTime]=10" \
    "$BASE/admin.php?tab=settings" >/dev/null
[ "$(jq -r '.subTitle' "$RT/config.json")" = "fork testing" ] || fail "settings did not persist"
[ "$(jq -r '.expireTime' "$RT/config.json")" = "10" ] || fail "expireTime did not persist"

echo "ALL E2E CHECKS PASSED"
