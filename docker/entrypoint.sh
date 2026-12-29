#!/usr/bin/env bash
# Uguu container entrypoint.
#
# Runtime dirs are prepared and database migrations are applied before
# php-fpm and nginx start. Pass a command to run it directly instead (e.g.
# `php /app/dist/bin/expire.php` from an external cron or Kubernetes CronJob).
set -euo pipefail

DIST_DIR=${DIST_DIR:-/app/dist}
FILES_DIR=${FILES_DIR:-/var/www/files}
DB_DIR=${DB_DIR:-/var/www/db}
NGINX_USER=${NGINX_USER:-nginx}

if [ "$#" -gt 0 ]; then
  exec "$@"
fi

# Ensure runtime dirs.
mkdir -p "$FILES_DIR" "$DB_DIR" /run/nginx /var/cache/nginx
chown -R "$NGINX_USER":"$NGINX_USER" "$FILES_DIR" "$DB_DIR" /run/nginx /var/cache/nginx

CONFIG_JSON="$DIST_DIR/config.json"
if [ ! -r "$CONFIG_JSON" ]; then
  echo "ERROR: $CONFIG_JSON is not readable; cannot start Uguu" >&2
  exit 1
fi

DB_PATH=$(jq -r '.DB_PATH // "/var/www/db/uguu.sq3"' "$CONFIG_JSON")
FILES_ROOT=$(jq -r '.FILES_ROOT // "/var/www/files/"' "$CONFIG_JSON")
UPLOAD_TMP="${FILES_ROOT%/}/.tmp"

mkdir -p "$(dirname "$DB_PATH")" "$FILES_ROOT" "$UPLOAD_TMP"
chown -R "$NGINX_USER":"$NGINX_USER" "$(dirname "$DB_PATH")" "$FILES_ROOT" "$UPLOAD_TMP"

MIGRATE="$DIST_DIR/bin/migrate.php"
if [ ! -f "$MIGRATE" ]; then
  echo "ERROR: migration runner not found at $MIGRATE" >&2
  exit 1
fi

echo "Running database migrations..."
php "$MIGRATE"
if [ -f "$DB_PATH" ]; then
  chown "$NGINX_USER":"$NGINX_USER" "$DB_PATH"
fi

# Built-in expiry loop (0 disables; external cron / Kubernetes CronJob still works).
EXPIRE_INTERVAL=${UGUU_EXPIRE_INTERVAL:-300}
if ! [[ "$EXPIRE_INTERVAL" =~ ^[0-9]+$ ]]; then
  echo "ERROR: UGUU_EXPIRE_INTERVAL must be a non-negative integer (seconds)" >&2
  exit 1
fi

EXPIRE_PID=""
if [ "$EXPIRE_INTERVAL" -gt 0 ]; then
  while true; do
    sleep "$EXPIRE_INTERVAL"
    php "$DIST_DIR/bin/expire.php" || true
  done &
  EXPIRE_PID=$!
fi

# Start PHP-FPM (background)
/usr/sbin/php-fpm -F &
PHP_FPM_PID=$!

# Start Nginx (background)
nginx -g 'daemon off;' &
NGINX_PID=$!

echo "Started PHP-FPM (PID: $PHP_FPM_PID) and Nginx (PID: $NGINX_PID)"
if [ -n "$EXPIRE_PID" ]; then
  echo "Started expiry loop (PID: $EXPIRE_PID, interval: ${EXPIRE_INTERVAL}s)"
fi

# Propagate failure when a service exits instead of hiding it.
WAIT_PIDS=("$PHP_FPM_PID" "$NGINX_PID")
if [ -n "$EXPIRE_PID" ]; then
  WAIT_PIDS+=("$EXPIRE_PID")
fi

if wait -n "${WAIT_PIDS[@]}"; then
  status=0
else
  status=$?
fi

echo "A service exited with status $status; stopping remaining services..." >&2
kill "${WAIT_PIDS[@]}" 2>/dev/null || true
exit "$status"
