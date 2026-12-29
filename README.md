# Uguu ~ wavee fork 2.2.0

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](https://www.gnu.org/licenses/gpl-3.0)

A maintained, security-hardened fork of [Uguu](https://github.com/nokonoko/uguu), a lightweight temporary file host with drag & drop, paste, click and API uploading.

**Origin & credits.** Uguu was created by Go Johansson (neku@pomf.se / nokonoko) and is based on [Pomf](https://github.com/pomf/pomf), written by Emma Lejack & Go Johansson with help from the open source community. This fork keeps the upstream attribution and remains free software under the [GPL-3.0](LICENSE) license. The `wavee` fork adds operational features and hardening for a private deployment; it is not affiliated with uguu.se.

## What differs from upstream

| Area | Upstream Uguu | wavee fork 2.2.0 |
| --- | --- | --- |
| Security headers / CSP | Basic upload serving | Strict CSP per page/endpoint (nonce for admin, `'none'` for API/health), HSTS, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`; `/files/` served as opaque `application/octet-stream` with `Content-Disposition: attachment` and sandbox CSP so uploads never execute on the origin |
| Lifecycle / expiry / migrations | Static expiry checker, ad-hoc schema | Versioned, idempotent migrations (`bin/migrate.php`) on startup, `ExpiryService`, built-in expiry loop in the entrypoint (`UGUU_EXPIRE_INTERVAL`) plus standalone `bin/expire.php` for cron/CronJob, `files.expires_at` column |
| Rate limits | Simple per-IP counters | Atomic APCu-backed limits (files, bytes, delete/check buckets, admin login lockout) with trusted-proxy IP resolution |
| Chunked uploads | Basic chunk support | Resumable chunked uploads with per-chunk validation, retry of final assembly, chunk GC, and support for `uguu_chunk.expire` |
| Per-upload expiry | One global `expireTime` | `?expire=` / POST `expire` / `uguu_chunk.expire` accepts `30m\|1h\|6h\|12h\|1d\|3d\|7d`, capped at the configured default; absolute unix `expires_at` returned with each upload |
| Admin settings & permanent files | No admin dashboard | Password-gated `/admin.php` with CSRF protection, strict config whitelist editing applied atomically via `Config::reload()`, permanent uploads under `/wave/files/` (outside temporary expiry), safe inline preview / forced downloads |
| Paste viewer | Plain text file download | Dedicated read-only paste viewer for short text uploads with syntax highlighting |
| Health / metrics | None | `/healthz` (JSON, `no-store`, `default-src 'none'`) for Docker `HEALTHCHECK` and orchestrators; `/metrics` (Prometheus text, admin session or loopback only) |
| Tests / CI | PHPUnit + basic checks | PHPUnit + PHP lint, e2e, nginx/header smoke, headless browser smoke, container image validation and provenance/SBOM attestations |

Requirements: **Nginx + PHP 8.3 + APCu + SQLite** (MySQL/PostgreSQL schemas are also shipped in `src/static/dbSchemas/`). Bun is used only at build time to compile templates and front-end assets; the deployed application runs on PHP.

## Quick start

### Docker

```sh
docker build -t uguu-wavee:2.2.0 .
docker run -d --name uguu \
  -p 8080:8080 \
  -v uguu-files:/var/www/files \
  -v uguu-db:/var/www/db \
  -e UGUU_ADMIN_PASSWORD='a-long-random-secret-of-at-least-20-chars' \
  uguu-wavee:2.2.0
```

The container runs migrations, then starts php-fpm, nginx and the built-in expiry loop (every 300 s by default). `HEALTHCHECK` probes `http://127.0.0.1:8080/healthz`. Set `UGUU_EXPIRE_INTERVAL=0` to run expiry externally instead.

### Local build

```sh
bun install --frozen-lockfile
make build-prod
make install          # assembles ./dist and installs PHP deps via composer
make dist             # produces uguu-2.2.0.tar.xz
```

`src/config.json` is the canonical settings file (its `dest` key selects the deployment directory, `dist` by default, overridable with `DESTDIR`). PHP endpoints live in `dist/public/` and load `../config.json` and `../vendor/autoload.php`. Example nginx server blocks are in `src/static/nginxExamples/`, and the production container config is `docker/nginx.conf`.

## Configuration & environment reference

`src/config.json` holds defaults; `UGUU_*` environment variables override matching config keys (APCu caches the loaded config briefly, and `Config::reload()` invalidates it after admin edits).

| Key | Default | Env override | Meaning |
| --- | --- | --- | --- |
| `pkgVersion` | `2.2.0` | — | Release/version stamp |
| `DOMAIN`, `FILE_DOMAIN` | `uguu.wavee.ovh`, `uguu.wavee.ovh/files` | `UGUU_DOMAIN`, `UGUU_FILE_DOMAIN` | Base URL for API/delete links and file URLs |
| `siteName`, `subTitle` | `uguu`, `temporary file sharing` | `UGUU_SITE_NAME` | Site branding |
| `max_upload_size` | `200` (MiB) | `UGUU_MAX_UPLOAD_SIZE` | Maximum upload size; keep in sync with nginx `client_max_body_size` and PHP `upload_max_filesize` |
| `expireTime`, `expireTimeUnit` | `14`, `days` | `UGUU_EXPIRE_TIME`, `UGUU_EXPIRE_TIME_UNIT` | Default lifetime and upper cap for per-upload `expire=` |
| `permanent_max_mb` | `512` | `UGUU_PERMANENT_MAX_MB` | Cap for permanent admin uploads |
| `DB_MODE`, `DB_PATH` | `sqlite`, `/var/www/db/uguu.sq3` | `UGUU_DB_MODE`, `UGUU_DB_PATH`, `UGUU_DB_USER`, `UGUU_DB_PASS` | Database connection |
| `FILES_ROOT` | `/var/www/files/` | `UGUU_FILES_ROOT` | Temporary upload storage; `.tmp/` is private, `.wave/` holds permanent files |
| `RATE_LIMIT`, `RATE_LIMIT_TIMEOUT`, `RATE_LIMIT_FILES` | `true`, `60`, `5` | `UGUU_RATE_LIMIT`, `UGUU_RATE_LIMIT_TIMEOUT`, `UGUU_RATE_LIMIT_FILES`, `UGUU_RATE_LIMIT_BYTES_MB` | Atomic APCu rate limiting |
| `FILTER_MODE`, `FILTER_EXTENSIONS`, `FILTER_MIME` | `true`, … , `[]` | `UGUU_FILTER_MODE` | Extension/MIME blacklist or whitelist |
| `LOG_IP`, `ANTI_DUPE`, `BLACKLIST_DB` | `false`, `false`, `false` | `UGUU_LOG_IP`, `UGUU_ANTI_DUPE`, `UGUU_BLACKLIST_DB` | Privacy/dedupe/hash-blacklist toggles (`ANTI_DUPE` is off in this fork) |
| `DEBUG`, `BENCHMARK_MODE` | `false`, `false` | `UGUU_DEBUG`, `UGUU_BENCHMARK_MODE` | Development/benchmark switches |
| `abuseContact`, `infoContact` | see `src/config.json` | `UGUU_ABUSE_CONTACT`, `UGUU_INFO_CONTACT` | Contact addresses |

Container-only environment variables:

| Variable | Default | Meaning |
| --- | --- | --- |
| `UGUU_EXPIRE_INTERVAL` | `300` | Seconds between built-in `php "$DIST_DIR/bin/expire.php"` runs. Must be a non-negative integer; `0` disables the loop. |
| `UGUU_ADMIN_PASSWORD` | unset | Enables `/admin.php` when set to a string of at least 20 characters. Unset/short values make the admin endpoint return 404. |
| `DIST_DIR`, `FILES_DIR`, `DB_DIR`, `NGINX_USER` | `/app/dist`, `/var/www/files`, `/var/www/db`, `nginx` | Entrypoint paths/ownership. |

## API reference

Uploads go to `POST /upload.php` as `multipart/form-data` with a `files[]` field (multiple files supported). `?output=` selects the response format; default is `json`:

| `output` | Content-Type | Response |
| --- | --- | --- |
| `json` | `application/json` | `{"success":true,"files":[{"hash":…,"filename":…,"url":…,"size":…,"dupe":…,"expires_at":…,"delete":{"token":…,"url":…}}]}` |
| `text` | `text/plain` | One file URL per line; errors as `ERROR: (<code>) <description>` |
| `csv` | `text/csv` | Header `"name","url","hash","size","expires_at"` and quoted rows |
| `html` | `text/html` | `<a href="…">…</a><br>` links; errors as `<p>ERROR: …</p>` |
| `gyazo` | `text/plain` | Gyazo-style plain text URL output (`output=gyazo` uses the text renderer) |

Errors return HTTP 4xx/5xx with `{"success":false,"errorcode":…,"description":…}` in JSON mode.

### Per-upload expiry

Pass `expire` as a query parameter (`?expire=1h`), a POST field, or `uguu_chunk.expire` for chunked uploads. Accepted values: `30m`, `1h`, `6h`, `12h`, `1d`, `3d`, `7d` (integer + unit). Values longer than `Config::expireSeconds(config)` (default 14 days) or malformed values are rejected with HTTP 400. The chosen absolute unix timestamp is stored in `files.expires_at` and returned in `expires_at`; omitted `expire` uses the default lifetime.

```sh
curl -F 'files[]=@photo.png' 'https://uguu.wavee.ovh/upload.php?expire=1h'
curl -F 'files[]=@photo.png' -F 'expire=30m' 'https://uguu.wavee.ovh/upload.php?output=text'
curl -F 'files[]=@big.iso' -F 'expire=6h' 'https://uguu.wavee.ovh/upload.php?uguu_chunk=1&chunk=0&chunks=3'
```

### Delete tokens

Every successful upload includes `delete.token` and `delete.url` (a link to `/delete.php?token=…`, which shows a confirmation page without deleting anything). Only the SHA-256 hash of the 256-bit random token is stored. `POST /delete.php` with `token=<token>` deletes the file and returns JSON; `POST /delete.php` with `action=check_recent&tokens[]=…` checks which tokens are still live. Cross-origin requests are rejected and attempts are rate limited per IP. There is no admin override for deleting a protected file by token.

### Health & metrics

* `GET /healthz` — JSON liveness probe with `Cache-Control: no-store` and `Content-Security-Policy: default-src 'none'`. Used by the Docker `HEALTHCHECK`.
* `GET /metrics` — Prometheus text metrics, restricted to an authenticated admin session or loopback (`127.0.0.1` / `::1`). Do not expose it publicly.

## Expiry scheduling

Temporary uploads use `COALESCE(expires_at, date + default)`. Expiry can be driven in two ways (or both):

1. **Built-in loop (default).** After migrations, `docker/entrypoint.sh` starts a background loop that sleeps `UGUU_EXPIRE_INTERVAL` seconds (default `300`) and runs `php "$DIST_DIR/bin/expire.php"`, ignoring transient failures. Its PID is tracked alongside php-fpm and nginx for shutdown; invalid non-numeric values fail startup.
2. **External cron / Kubernetes CronJob.** Set `UGUU_EXPIRE_INTERVAL=0` and run the same image with a direct command (entrypoint execs it without starting the web services):

```sh
docker run --rm -v uguu-files:/var/www/files -v uguu-db:/var/www/db \
  uguu-wavee:2.2.0 php /app/dist/bin/expire.php
```

```yaml
apiVersion: batch/v1
kind: CronJob
metadata:
  name: uguu-expire
spec:
  schedule: "*/10 * * * *"
  jobTemplate:
    spec:
      template:
        spec:
          containers:
            - name: expire
              image: uguu-wavee:2.2.0
              command: ["php", "/app/dist/bin/expire.php"]
              volumeMounts:
                - { name: files, mountPath: /var/www/files }
                - { name: db, mountPath: /var/www/db }
          restartPolicy: OnFailure
          volumes:
            - name: files
              persistentVolumeClaim: { claimName: uguu-files }
            - name: db
              persistentVolumeClaim: { claimName: uguu-db }
```

Expiry removes both the database row and the file on disk; it never touches `/var/www/files/.wave/` (permanent admin uploads) or the private `.tmp/` staging directories.

## Admin features

`/admin.php` is disabled (404) unless `UGUU_ADMIN_PASSWORD` is set to at least 20 characters. It uses a `Secure`, `HttpOnly`, `SameSite=Strict` session cookie scoped to `/admin.php`, CSRF tokens on state-changing requests, and APCu-backed login lockout (10 failed attempts / 15 minutes per trusted IP).

The dashboard provides:

* Listing, inspection and deletion of temporary uploads, plus extending expiry.
* Permanent uploads stored under `/var/www/files/.wave/` and served from `/wave/files/<name>` (excluded from expiry). Safe image/audio/video/PDF/text types render inline; HTML, SVG, JS and unknown types are forced to `attachment` downloads.
* A settings panel that edits a strict whitelist of `config.json` keys atomically and calls `Config::reload()` so changes take effect without a rebuild or restart.
* Operational visibility via `/metrics` when authenticated.

## Security model

* Uploaded files are never executed or rendered as documents on the site origin: `/files/` forces `application/octet-stream`, `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer` and a sandbox CSP. Dotfiles and chunk staging directories return 404.
* Strict CSP is emitted per response type; pages use `'self'`, the admin page uses a per-request script nonce, and API/health endpoints use `default-src 'none'`. No inline scripts or eval.
* Cross-origin upload and delete requests are rejected unless the `Origin` matches the configured host.
* Extension/MIME filtering, hash blacklisting (optional), atomic rate limits (files, bytes, delete/checks, admin login), trusted-proxy IP resolution (`real_ip` restricted to cluster/loopback ranges), and secret delete tokens with hashed storage.
* Uploader IPs are not recorded (`LOG_IP: false` by default); admin upload metadata records original name, size and MIME but not the uploader's IP.

## Testing

`tests/php-conf.d/99-uguu.ini` enables `pdo_sqlite` and `apcu` without root, so all suites run unprivileged:

```sh
make test          # php -l + PHPUnit (no web server needed)
make test-e2e      # real install layout + PHP built-in server + curl + sqlite3
make test-nginx    # nginx + php-fpm: security headers, /files/ hardening, CSP
make test-browser  # headless Chromium: page bundles, theme, paste highlighting
```

PHP code follows PSR-12: `src/vendor/bin/php-cs-fixer fix --dry-run --config=.php-cs-fixer.dist.php`.

## Upgrading from upstream Uguu

This fork intentionally allows breaking changes relative to upstream:

* **Runtime layout:** deploy the `dist/` tree (built with `make build-prod && make install`) under PHP 8.3 + nginx + APCu; upstream's older PHP/Apache or single-directory layouts are not supported.
* **Database:** run `php /app/dist/bin/migrate.php` before serving traffic (the container does this automatically). Migrations add `files.expires_at` and related metadata tables in place; no data wipe is required, and legacy `NULL` `expires_at` rows continue to use `date + expireTime`.
* **Configuration:** `src/config.json` adds fork keys such as `permanent_max_mb` and `RATE_LIMIT_BYTES_MB`; start from this fork's `src/config.json` rather than copying an upstream config verbatim. `UGUU_*` env overrides are honoured.
* **Behavior:** `/files/` responses are always attachments with opaque MIME and no-store caching, so clients relying on inline rendering of uploaded HTML/images from the upload domain must use a separate file domain or permanent `/wave/files/` uploads. Delete tokens are required for user-initiated deletion; `ANTI_DUPE` remains off.
* **Containers:** direct commands passed to the entrypoint are executed instead of starting php-fpm/nginx, so existing `php /app/dist/bin/expire.php` CronJobs keep working. `UGUU_EXPIRE_INTERVAL` is new and defaults to `300`.

## License

Uguu is free software released under the terms of the GPL-3.0 license. See `LICENSE`.
