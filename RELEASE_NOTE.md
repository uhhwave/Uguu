## Uguu 2.2.0 (wavee fork)

This release turns the fork into a self-contained, operationally maintained Uguu deployment: per-upload expiry, a built-in expiry loop, health/metrics endpoints, and a password-gated admin dashboard for settings and permanent files.

### Highlights

* **Per-upload expiry:** `?expire=` / POST `expire` / `uguu_chunk.expire` accepts `30m|1h|6h|12h|1d|3d|7d` (integer + unit), capped by `Config::expireSeconds(config)` (default 14 days). Invalid values return HTTP 400. Absolute unix `expires_at` is stored in `files.expires_at` (migration v3, nullable; `NULL` keeps the legacy default) and included in upload responses.
* **Built-in expiry loop:** `docker/entrypoint.sh` starts a background `php "$DIST_DIR/bin/expire.php"` loop every `UGUU_EXPIRE_INTERVAL` seconds (default `300`, `0` disables, non-numeric fails startup). Its PID is included in `wait -n` and shutdown. Direct command exec is unchanged, so external cron / Kubernetes CronJob usage still works.
* **Health & metrics:** `/healthz` returns JSON with `no-store` and `default-src 'none'` and is now the Docker `HEALTHCHECK` target. `/metrics` exposes Prometheus text restricted to an admin session or loopback.
* **Admin settings & permanent files:** `/admin.php` (enabled only with `UGUU_ADMIN_PASSWORD` of at least 20 characters) edits a strict whitelist of `config.json` keys atomically with `Config::reload()`, manages temporary uploads, and hosts permanent files under `/wave/files/` outside the expiry path.
* **Lifecycle & hardening:** versioned idempotent migrations on startup, `ExpiryService`, atomic APCu rate limits, resumable chunked uploads, secret delete tokens (hash-only storage), paste viewer, strict per-response CSP and download protections, plus PHPUnit, e2e, nginx, and browser smoke tests.

### Upgrade notes

* Run `php /app/dist/bin/migrate.php` before serving traffic — the container entrypoint does this automatically. Migrations are idempotent and upgrade existing databases in place; legacy rows with `expires_at = NULL` continue to use `date + expireTime`.
* Start from this fork's `src/config.json` (`pkgVersion: 2.2.0`) rather than an upstream config: it includes fork-only keys (`permanent_max_mb`, `RATE_LIMIT_BYTES_MB`). `UGUU_*` environment variables override matching config keys.
* `UGUU_EXPIRE_INTERVAL=300` is default in the image; set `0` if you already run `php /app/dist/bin/expire.php` via an external CronJob. Passing a command to the entrypoint still execs it directly instead of starting web services.
* Set `UGUU_ADMIN_PASSWORD` (>= 20 characters) to enable `/admin.php`; leaving it unset keeps the admin endpoint returning 404.
* Breaking changes vs upstream are intentional: PHP 8.3 + nginx + APCu + `dist/` deployment layout, strict CSP and forced-attachment downloads on `/files/`, and token-based deletion. `ANTI_DUPE` remains off.
