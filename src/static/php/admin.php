<?php

/*
 * Private Uguu admin dashboard.
 * Access is disabled unless UGUU_ADMIN_PASSWORD is supplied by a Kubernetes
 * Secret. Upload metadata is available only for uploads made after tracking
 * starts.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$scriptNonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; script-src 'nonce-{$scriptNonce}'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$adminPassword = getenv('UGUU_ADMIN_PASSWORD');
if (!is_string($adminPassword) || strlen($adminPassword) < 20) {
    http_response_code(404);
    exit('Not found');
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '3600');
session_name('uguu_admin');
session_set_cookie_params([
    'lifetime' => 3600,
    'path' => '/admin.php',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

date_default_timezone_set('UTC');
// Assembling a large permanent upload can take a while on a slow volume.
@set_time_limit(300);

function uguuAdminEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function uguuAdminClientIp(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
}

function uguuAdminLoginAllowed(): bool
{
    $key = 'uguu-admin-login-' . hash('sha256', uguuAdminClientIp());
    if (function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled()) {
        $count = apcu_fetch($key, $found);
        if (!$found) {
            apcu_add($key, 1, 900);
            return true;
        }
        if ((int) $count >= 10) {
            return false;
        }
        apcu_inc($key);
        return true;
    }

    $now = time();
    $attempts = $_SESSION['uguu_admin_login_attempts'] ?? ['start' => $now, 'count' => 0];
    if (($now - (int) ($attempts['start'] ?? 0)) > 900) {
        $attempts = ['start' => $now, 'count' => 0];
    }
    $attempts['count'] = (int) ($attempts['count'] ?? 0) + 1;
    $_SESSION['uguu_admin_login_attempts'] = $attempts;
    return $attempts['count'] <= 10;
}

function uguuAdminCsrf(): string
{
    if (!isset($_SESSION['uguu_admin_csrf']) || !is_string($_SESSION['uguu_admin_csrf'])) {
        $_SESSION['uguu_admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['uguu_admin_csrf'];
}

function uguuAdminValidCsrf(): bool
{
    $posted = (string) ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    return $posted !== '' && hash_equals(uguuAdminCsrf(), $posted);
}

function uguuAdminExpirySeconds(array $config): int
{
    $amount = max(1, (int) ($config['expireTime'] ?? 14));
    $unit = strtoupper((string) ($config['expireTimeUnit'] ?? 'DAYS'));
    // multipliers cause php sucks at time math
    $multipliers = [
        'SECONDS' => 1,
        'MINUTES' => 60,
        'HOURS' => 3600,
        'DAYS' => 86400,
        'WEEKS' => 604800,
        'MONTHS' => 2592000,
        'YEARS' => 31536000,
    ];
    return $amount * ($multipliers[$unit] ?? 86400);
}

function uguuAdminTimestamp($value): ?int
{
    if (is_numeric($value)) {
        $timestamp = (int) $value;
        if ($timestamp > 100000000000) {
            $timestamp = (int) floor($timestamp / 1000);
        }
        return $timestamp > 0 ? $timestamp : null;
    }
    $timestamp = strtotime((string) $value);
    return $timestamp !== false ? $timestamp : null;
}

function uguuAdminFormatBytes(int $bytes): string
{
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    $size = max(0, $bytes);
    $power = 0;
    while ($size >= 1024 && $power < count($units) - 1) {
        $size /= 1024;
        $power++;
    }
    return ($power === 0 ? number_format((int) $size) : number_format($size, 1)) . ' ' . $units[$power];
}

function uguuAdminDate(?int $timestamp): string
{
    return $timestamp !== null ? gmdate('Y-m-d H:i', $timestamp) . ' UTC' : 'Unknown';
}

function uguuAdminFileUrl(array $config, string $filename): ?string
{
    $base = trim((string) ($config['FILE_DOMAIN'] ?? ''));
    if ($base === '') {
        return null;
    }
    if (!preg_match('#^https?://#i', $base)) {
        $base = 'https://' . $base;
    }
    $parts = parse_url($base);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
        return null;
    }

    $url = strtolower((string) $parts['scheme']) . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $url .= ':' . (int) $parts['port'];
    }
    $url .= rtrim((string) ($parts['path'] ?? ''), '/') . '/' . rawurlencode($filename);
    return $url;
}

function uguuAdminIsTextMime(string $mime): bool
{
    $mime = strtolower(trim(explode(';', $mime, 2)[0]));
    return str_starts_with($mime, 'text/') || in_array($mime, [
        'application/json',
        'application/ld+json',
        'application/xml',
        'application/javascript',
        'application/x-javascript',
        'application/yaml',
        'application/x-yaml',
        'application/toml',
        'application/sql',
        'application/x-empty',
    ], true);
}

function uguuAdminFileCategory(string $mime): string
{
    $mime = strtolower(trim(explode(';', $mime, 2)[0]));
    if (uguuAdminIsTextMime($mime)) {
        return 'text';
    }
    foreach (['image', 'video', 'audio'] as $category) {
        if (str_starts_with($mime, $category . '/')) {
            return $category;
        }
    }
    if (in_array($mime, [
        'application/zip',
        'application/x-7z-compressed',
        'application/x-rar-compressed',
        'application/x-tar',
        'application/gzip',
        'application/x-bzip2',
    ], true)) {
        return 'archive';
    }
    if (
        in_array($mime, ['application/pdf', 'application/rtf', 'application/msword'], true) ||
        str_starts_with($mime, 'application/vnd.openxmlformats-officedocument.') ||
        str_starts_with($mime, 'application/vnd.ms-')
    ) {
        return 'document';
    }
    return 'other';
}

function uguuAdminReadPreview(array $file): array
{
    $limit = 8192;
    $handle = @fopen((string) ($file['path'] ?? ''), 'rb');
    if ($handle === false) {
        throw new RuntimeException('The file could not be opened for preview.');
    }
    try {
        $content = fread($handle, $limit + 4);
    } finally {
        fclose($handle);
    }
    if ($content === false) {
        throw new RuntimeException('The file preview could not be read.');
    }

    $truncated = (int) ($file['size'] ?? 0) > $limit || strlen($content) > $limit;
    if (strlen($content) > $limit) {
        $content = substr($content, 0, $limit);
    }
    if ($truncated) {
        for ($i = 0; $i < 4 && $content !== '' && preg_match('//u', $content) !== 1; $i++) {
            $content = substr($content, 0, -1);
        }
    }
    if (
        str_contains($content, "\0") || preg_match('//u', $content) !== 1 ||
        preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 1
    ) {
        throw new RuntimeException('This file is not safe to display as text.');
    }

    return ['content' => $content, 'truncated' => $truncated];
}

function uguuAdminLoadData(): array
{
    $raw = @file_get_contents(__DIR__ . '/../config.json');
    $config = json_decode((string) $raw, true);
    if (!is_array($config)) {
        throw new RuntimeException('The Uguu configuration could not be read.');
    }

    $dbPath = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/');
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec('PRAGMA query_only = ON');

    $metadata = [];
    try {
        foreach ($db->query('SELECT * FROM uguu_admin_uploads')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $metadata[(string) $row['filename']] = $row;
        }
    } catch (Throwable $e) {
        // The table appears with the first upload after this dashboard is installed.
    }

    $rows = $db->query('SELECT filename, date FROM files')->fetchAll(PDO::FETCH_ASSOC);
    $expirySeconds = uguuAdminExpirySeconds($config);
    $now = time();
    $files = [];
    $totalBytes = 0;
    $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
    foreach ($rows as $row) {
        $filename = (string) ($row['filename'] ?? '');
        if (
            $filename === '' || $filename[0] === '.' || basename($filename) !== $filename ||
            str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, '..')
        ) {
            continue;
        }
        $path = $filesRoot . '/' . $filename;
        if (!is_file($path)) {
            continue;
        }
        $size = @filesize($path);
        if ($size === false) {
            continue;
        }
        $meta = $metadata[$filename] ?? [];
        $uploadedAt = uguuAdminTimestamp($meta['uploaded_at'] ?? $row['date'] ?? null);
        if ($uploadedAt === null) {
            $mtime = @filemtime($path);
            $uploadedAt = $mtime !== false ? $mtime : $now;
        }
        $expiresAt = $uploadedAt + $expirySeconds;
        if ($expiresAt <= $now) {
            continue;
        }
        $ip = (string) ($meta['ip'] ?? 'unknown');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = 'unknown';
        }
        $modifiedAt = @filemtime($path);
        $detectedMime = $finfo !== null ? @$finfo->file($path) : false;
        $files[] = [
            'name' => $filename,
            'path' => $path,
            'original_name' => (string) ($meta['original_name'] ?? ''),
            'size' => (int) $size,
            'uploaded' => $uploadedAt,
            'expires' => $expiresAt,
            'ip' => $ip,
            'url' => uguuAdminFileUrl($config, $filename),
            'extension' => pathinfo($filename, PATHINFO_EXTENSION),
            'client_mime' => (string) ($meta['client_mime'] ?? ''),
            'detected_mime' => is_string($detectedMime) ? $detectedMime : '',
            'previewable' => is_string($detectedMime) && uguuAdminIsTextMime($detectedMime),
            'category' => is_string($detectedMime) ? uguuAdminFileCategory($detectedMime) : 'other',
            'modified' => $modifiedAt !== false ? $modifiedAt : null,
        ];
        $totalBytes += (int) $size;
    }

    usort($files, static fn(array $a, array $b): int => $b['uploaded'] <=> $a['uploaded']);
    $ipActivity = [];
    foreach ($files as $file) {
        if ($file['ip'] === 'unknown') {
            continue;
        }
        $ipActivity[$file['ip']][] = $file['uploaded'];
    }

    $suspiciousIps = [];
    foreach ($ipActivity as $ip => $timestamps) {
        sort($timestamps, SORT_NUMERIC);
        $left = 0;
        foreach ($timestamps as $right => $timestamp) {
            while ($timestamp - $timestamps[$left] > 900) {
                $left++;
            }
            if ($right - $left + 1 >= 10) {
                $suspiciousIps[$ip] = true;
                break;
            }
        }
    }

    $oldestExpiry = null;
    foreach ($files as $file) {
        if ($oldestExpiry === null || $file['expires'] < $oldestExpiry) {
            $oldestExpiry = $file['expires'];
        }
    }

    return [
        'files' => $files,
        'total_bytes' => $totalBytes,
        'oldest_expiry' => $oldestExpiry,
        'ip_activity' => $ipActivity,
        'suspicious_ips' => $suspiciousIps,
        'tracking_available' => count($ipActivity) > 0,
    ];
}

function uguuAdminValidFilename(string $filename): bool
{
    return $filename !== '' && $filename[0] !== '.' && basename($filename) === $filename &&
        !str_contains($filename, '/') && !str_contains($filename, '\\') && !str_contains($filename, '..');
}

function uguuAdminRemovalReason(string $reason): string
{
    $reason = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason) ?? '';
    $reason = trim(preg_replace('/\s+/', ' ', $reason) ?? '');
    return mb_substr($reason, 0, 500, 'UTF-8');
}

function uguuAdminDeleteUpload(string $filename, string $reason = ''): void
{
    if (!uguuAdminValidFilename($filename)) {
        throw new InvalidArgumentException('Invalid filename.');
    }

    $raw = @file_get_contents(__DIR__ . '/../config.json');
    $config = json_decode((string) $raw, true);
    if (!is_array($config)) {
        throw new RuntimeException('The Uguu configuration could not be read.');
    }
    $dbPath = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/');
    if ($filesRoot === '') {
        throw new RuntimeException('The Uguu storage directory is not configured.');
    }

    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec(
        'CREATE TABLE IF NOT EXISTS uguu_admin_removals (' .
        'filename TEXT PRIMARY KEY, reason TEXT NOT NULL, removed_at INTEGER NOT NULL)'
    );
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT 1 FROM files WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
        if ($stmt->fetchColumn() === false) {
            throw new OutOfBoundsException('This upload is no longer listed.');
        }

        $path = $filesRoot . '/' . $filename;
        if (!is_file($path)) {
            throw new OutOfBoundsException('The file is no longer in storage.');
        }
        if (!@unlink($path)) {
            throw new RuntimeException('The file could not be removed from storage.');
        }

        $stmt = $db->prepare(
            'INSERT OR REPLACE INTO uguu_admin_removals (filename, reason, removed_at) ' .
            'VALUES (:f, :r, :t)'
        );
        $stmt->execute([
            ':f' => $filename,
            ':r' => uguuAdminRemovalReason($reason),
            ':t' => time(),
        ]);
        $stmt = $db->prepare('DELETE FROM files WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
        foreach (['uguu_deletes', 'uguu_admin_uploads'] as $table) {
            $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
            $stmt->execute([':name' => $table]);
            if ($stmt->fetchColumn() !== false) {
                $stmt = $db->prepare("DELETE FROM {$table} WHERE filename = :f");
                $stmt->execute([':f' => $filename]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function uguuAdminJsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
}

/*
 * Permanent admin uploads ("wave" files).
 *
 * These live in a dot-directory inside the Uguu files volume: that keeps them
 * out of the temporary /files/ route and out of the expiry job, while still
 * putting them on master-pvc so the nightly restic backup covers them.
 */
const UGUU_PERMANENT_CHUNK_BYTES = 95 * 1024 * 1024; // Cloudflare rejects bodies over ~100 MB
const UGUU_PERMANENT_MAX_CHUNKS = 16;                // 16 x 95 MB > 512 MB cap

function uguuAdminConfig(): array
{
    $raw = @file_get_contents(__DIR__ . '/../config.json');
    $config = json_decode((string) $raw, true);
    if (!is_array($config)) {
        throw new RuntimeException('The Uguu configuration could not be read.');
    }
    return $config;
}

function uguuAdminPermanentPaths(): array
{
    $config = uguuAdminConfig();
    $root = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/');
    if ($root === '') {
        throw new RuntimeException('The Uguu storage directory is not configured.');
    }
    return [
        'root' => $root,
        'dir' => $root . '/.wave',
        'chunks' => $root . '/.wave-chunks',
    ];
}

function uguuAdminPermanentMaxBytes(): int
{
    $config = uguuAdminConfig();
    $mb = max(1, min(4096, (int) ($config['permanent_max_mb'] ?? 512)));
    return $mb * 1024 * 1024;
}

function uguuAdminValidSlug(string $slug): bool
{
    return $slug !== '' && strlen($slug) <= 160 &&
        preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $slug) === 1 &&
        !str_contains($slug, '..');
}

function uguuAdminPermanentSlug(string $input, string $originalName): string
{
    $name = trim($input) !== '' ? trim($input) : $originalName;
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
    $name = preg_replace('/\s+/u', '-', $name) ?? '';
    $name = preg_replace('/[^A-Za-z0-9._-]+/u', '-', $name) ?? '';
    $name = preg_replace('/-+/', '-', $name) ?? '';
    $name = trim($name, '.-');
    if ($name === '') {
        throw new InvalidArgumentException('Enter a name for the public URL.');
    }

    // Add the source extension only when the chosen name has none of its own.
    if (pathinfo($name, PATHINFO_EXTENSION) === '') {
        $source = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $source = substr(preg_replace('/[^a-z0-9]/', '', $source) ?? '', 0, 16);
        if ($source !== '') {
            $name .= '.' . $source;
        }
    }
    if (strlen($name) > 160) {
        $extension = (string) pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' ? '.' . $extension : '';
        $name = rtrim(substr($name, 0, max(1, 160 - strlen($suffix))), '.-_') . $suffix;
    }
    if (!uguuAdminValidSlug($name)) {
        throw new InvalidArgumentException('Use letters, numbers, dots, dashes and underscores for the URL name.');
    }
    return $name;
}

function uguuAdminPermanentUrl(array $config, string $slug): ?string
{
    $base = trim((string) ($config['FILE_DOMAIN'] ?? ''));
    if ($base === '') {
        $base = trim((string) ($config['DOMAIN'] ?? ''));
    }
    if ($base === '') {
        return null;
    }
    if (!preg_match('#^https?://#i', $base)) {
        $base = 'https://' . $base;
    }
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['host']) ||
        !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        return null;
    }
    $url = strtolower((string) $parts['scheme']) . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $url .= ':' . (int) $parts['port'];
    }
    return $url . '/wave/files/' . rawurlencode($slug);
}

function uguuAdminPermanentDb(): PDO
{
    $config = uguuAdminConfig();
    $dbPath = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    if ($dbPath === '') {
        throw new RuntimeException('The Uguu database is not configured.');
    }
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec(
        "CREATE TABLE IF NOT EXISTS uguu_permanent (" .
        "slug TEXT PRIMARY KEY, filename TEXT NOT NULL, " .
        "original_name TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', " .
        "size INTEGER NOT NULL DEFAULT 0, uploaded INTEGER NOT NULL DEFAULT 0, " .
        "updated INTEGER NOT NULL DEFAULT 0)"
    );
    return $db;
}

function uguuAdminLoadPermanent(): array
{
    $config = uguuAdminConfig();
    $paths = uguuAdminPermanentPaths();
    $db = uguuAdminPermanentDb();
    $rows = $db->query(
        'SELECT slug, filename, original_name, mime, size, uploaded FROM uguu_permanent ORDER BY uploaded DESC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
    $files = [];
    $totalBytes = 0;
    foreach ($rows as $row) {
        $slug = (string) ($row['slug'] ?? '');
        $filename = (string) ($row['filename'] ?? '');
        if (!uguuAdminValidSlug($slug) || !uguuAdminValidFilename($filename)) {
            continue;
        }
        $path = $paths['dir'] . '/' . $filename;
        if (!is_file($path)) {
            continue;
        }
        $size = @filesize($path);
        if ($size === false) {
            continue;
        }
        $mime = (string) ($row['mime'] ?? '');
        if ($mime === '' && $finfo !== null) {
            $detected = @$finfo->file($path);
            $mime = is_string($detected) ? $detected : '';
        }
        $uploaded = (int) ($row['uploaded'] ?? 0);
        if ($uploaded <= 0) {
            $mtime = @filemtime($path);
            $uploaded = $mtime !== false ? $mtime : time();
        }
        $modified = @filemtime($path);
        $files[] = [
            'slug' => $slug,
            'original_name' => (string) ($row['original_name'] ?? ''),
            'size' => (int) $size,
            'uploaded' => $uploaded,
            'modified' => $modified !== false ? $modified : null,
            'mime' => $mime,
            'category' => uguuAdminFileCategory($mime),
            'url' => uguuAdminPermanentUrl($config, $slug),
        ];
        $totalBytes += (int) $size;
    }
    return ['files' => $files, 'total_bytes' => $totalBytes];
}

function uguuAdminRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $entries = @scandir($dir);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                uguuAdminRemoveDir($path);
            } else {
                @unlink($path);
            }
        }
    }
    @rmdir($dir);
}

function uguuAdminPermanentError(string $message, int $status): void
{
    uguuAdminJsonResponse(['success' => false, 'error' => $message], $status);
}

function uguuAdminHandlePermanentChunk(): void
{
    $meta = json_decode((string) ($_POST['uguu_wave_chunk'] ?? ''), true);
    if (!is_array($meta)) {
        uguuAdminPermanentError('Invalid chunk metadata.', 400);
    }
    $id = (string) ($meta['id'] ?? '');
    $index = (int) ($meta['index'] ?? -1);
    $total = (int) ($meta['total'] ?? 0);
    $size = (int) ($meta['size'] ?? 0);
    $name = basename(str_replace('\\', '/', (string) ($meta['name'] ?? 'file')));
    $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? 'file';
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'file';
    }
    if (strlen($name) > 200) {
        $name = substr($name, 0, 200);
    }
    $type = (string) ($meta['type'] ?? '');
    if (!preg_match('#^[A-Za-z0-9.+-]{1,64}/[A-Za-z0-9.+-]{1,64}$#', $type)) {
        $type = 'application/octet-stream';
    }
    $slugInput = (string) ($meta['slug'] ?? '');
    if (strlen($slugInput) > 240) {
        uguuAdminPermanentError('That URL name is too long.', 400);
    }

    $maxBytes = uguuAdminPermanentMaxBytes();
    if (!preg_match('/^[a-f0-9]{16,64}$/', $id) || $total < 1 ||
        $total > UGUU_PERMANENT_MAX_CHUNKS || $index < 0 || $index >= $total) {
        uguuAdminPermanentError('Invalid chunk metadata.', 400);
    }
    if ($size < 1 || $size > $maxBytes) {
        uguuAdminPermanentError('That file is too big for permanent storage (limit ' .
            uguuAdminFormatBytes($maxBytes) . ').', 413);
    }

    $chunkError = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
    $chunkSize = (int) ($_FILES['file']['size'] ?? 0);
    $tmpName = (string) ($_FILES['file']['tmp_name'] ?? '');
    if ($chunkError !== UPLOAD_ERR_OK || $chunkSize < 1 || $tmpName === '' || !is_uploaded_file($tmpName)) {
        uguuAdminPermanentError('No chunk data was received.', 400);
    }
    if ($chunkSize > UGUU_PERMANENT_CHUNK_BYTES) {
        uguuAdminPermanentError('Chunk too big; upload it in smaller pieces.', 413);
    }

    $paths = uguuAdminPermanentPaths();
    foreach ([$paths['dir'], $paths['chunks']] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            uguuAdminPermanentError('The storage directory could not be prepared.', 500);
        }
    }
    $free = @disk_free_space($paths['root']);
    if ($free !== false && $free < ($size * 2 + 256 * 1024 * 1024)) {
        uguuAdminPermanentError('Not enough free storage space right now.', 507);
    }

    // Resolve and reserve the URL name on the first chunk so a collision fails
    // immediately instead of after uploading hundreds of megabytes.
    try {
        $slug = uguuAdminPermanentSlug($slugInput, $name);
    } catch (InvalidArgumentException $e) {
        uguuAdminPermanentError($e->getMessage(), 400);
    }
    $target = $paths['dir'] . '/' . $slug;
    $db = uguuAdminPermanentDb();
    $stmt = $db->prepare('SELECT 1 FROM uguu_permanent WHERE slug = :s');
    $stmt->execute([':s' => $slug]);
    if ($stmt->fetchColumn() !== false || is_file($target)) {
        uguuAdminPermanentError('That URL name is already in use. Pick another.', 409);
    }

    $dir = $paths['chunks'] . '/' . $id;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        uguuAdminPermanentError('The chunk directory could not be created.', 500);
    }
    $metaFile = $dir . '/meta.json';
    $expected = ['total' => $total, 'size' => $size, 'slug' => $slug, 'name' => $name, 'type' => $type];
    if (is_file($metaFile)) {
        $stored = json_decode((string) @file_get_contents($metaFile), true);
        if (!is_array($stored) || (int) ($stored['total'] ?? -1) !== $total ||
            (int) ($stored['size'] ?? -1) !== $size || (string) ($stored['slug'] ?? '') !== $slug) {
            uguuAdminPermanentError('Chunk upload metadata changed.', 409);
        }
    } elseif (@file_put_contents($metaFile, json_encode($expected), LOCK_EX) === false) {
        uguuAdminPermanentError('The chunk metadata could not be written.', 500);
    }
    $ownerFile = $dir . '/.owner';
    $owner = hash('sha256', session_id());
    if (is_file($ownerFile)) {
        if (trim((string) @file_get_contents($ownerFile)) !== $owner) {
            uguuAdminPermanentError('This upload belongs to another admin session.', 403);
        }
    } elseif (@file_put_contents($ownerFile, $owner, LOCK_EX) === false) {
        uguuAdminPermanentError('The chunk metadata could not be written.', 500);
    }

    // The parts must never add up to more than the declared file size.
    $existingBytes = 0;
    $entries = @scandir($dir);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if (preg_match('/^(\d+)\.part$/', $entry, $m) !== 1 || (int) $m[1] === $index) {
                continue;
            }
            $partSize = @filesize($dir . '/' . $entry);
            if ($partSize !== false) {
                $existingBytes += $partSize;
            }
        }
    }
    if ($existingBytes + $chunkSize > $size) {
        uguuAdminRemoveDir($dir);
        uguuAdminPermanentError('The chunks add up to more than the file size.', 400);
    }

    $part = $dir . '/' . $index . '.part';
    if (!@move_uploaded_file($tmpName, $part)) {
        uguuAdminPermanentError('The chunk could not be stored.', 500);
    }
    if ($index < $total - 1) {
        uguuAdminJsonResponse([
            'success' => true,
            'chunk' => ['received' => $index + 1, 'total' => $total],
        ]);
    }

    $assembled = $dir . '/assembled.tmp';
    $out = @fopen($assembled, 'wb');
    if ($out === false) {
        uguuAdminRemoveDir($dir);
        uguuAdminPermanentError('The file could not be assembled.', 500);
    }
    $ok = true;
    for ($i = 0; $i < $total; $i++) {
        $in = @fopen($dir . '/' . $i . '.part', 'rb');
        if ($in === false) {
            $ok = false;
            break;
        }
        while (!feof($in)) {
            $buf = fread($in, 4 * 1024 * 1024);
            if ($buf === false) {
                $ok = false;
                break;
            }
            if ($buf === '') {
                break;
            }
            if (fwrite($out, $buf) === false) {
                $ok = false;
                break;
            }
        }
        fclose($in);
        if (!$ok) {
            break;
        }
    }
    fclose($out);
    if (!$ok) {
        uguuAdminRemoveDir($dir);
        uguuAdminPermanentError('A chunk is missing; upload the file again.', 400);
    }
    clearstatcache(true, $assembled);
    $assembledSize = @filesize($assembled);
    if ($assembledSize === false || $assembledSize !== $size) {
        uguuAdminRemoveDir($dir);
        uguuAdminPermanentError('The assembled file has the wrong size.', 400);
    }

    $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
    $detected = $finfo !== null ? @$finfo->file($assembled) : false;
    $mime = is_string($detected) && $detected !== '' ? $detected : $type;
    $now = time();
    $moved = false;
    try {
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT 1 FROM uguu_permanent WHERE slug = :s');
        $stmt->execute([':s' => $slug]);
        if ($stmt->fetchColumn() !== false || is_file($target)) {
            throw new RuntimeException('That URL name was just taken. Try another.');
        }
        if (!@rename($assembled, $target)) {
            throw new RuntimeException('The assembled file could not be moved into place.');
        }
        $moved = true;
        @chmod($target, 0640);
        $stmt = $db->prepare(
            'INSERT INTO uguu_permanent (slug, filename, original_name, mime, size, uploaded, updated) ' .
            'VALUES (:slug, :filename, :original, :mime, :size, :uploaded, :updated)'
        );
        $stmt->execute([
            ':slug' => $slug,
            ':filename' => $slug,
            ':original' => $name,
            ':mime' => $mime,
            ':size' => $size,
            ':uploaded' => $now,
            ':updated' => $now,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($moved) {
            @unlink($target);
        }
        uguuAdminRemoveDir($dir);
        error_log('Uguu permanent upload failed: ' . $e->getMessage());
        uguuAdminPermanentError('The file could not be saved. Please try again.', 500);
    }
    uguuAdminRemoveDir($dir);
    uguuAdminJsonResponse([
        'success' => true,
        'slug' => $slug,
        'url' => uguuAdminPermanentUrl(uguuAdminConfig(), $slug),
        'size' => $size,
        'mime' => $mime,
    ]);
}

function uguuAdminDeletePermanent(string $slug): void
{
    if (!uguuAdminValidSlug($slug)) {
        throw new InvalidArgumentException('Invalid URL name.');
    }
    $paths = uguuAdminPermanentPaths();
    $db = uguuAdminPermanentDb();
    $stmt = $db->prepare('SELECT filename FROM uguu_permanent WHERE slug = :s');
    $stmt->execute([':s' => $slug]);
    $filename = $stmt->fetchColumn();
    if ($filename === false) {
        throw new OutOfBoundsException('That permanent file is no longer listed.');
    }
    $filename = (string) $filename;
    if (!uguuAdminValidFilename($filename)) {
        throw new RuntimeException('The stored filename is invalid.');
    }
    $path = $paths['dir'] . '/' . $filename;
    if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException('The file could not be removed from storage.');
    }
    $stmt = $db->prepare('DELETE FROM uguu_permanent WHERE slug = :s');
    $stmt->execute([':s' => $slug]);
}

function uguuAdminRenamePermanent(string $slug, string $newInput): array
{
    if (!uguuAdminValidSlug($slug)) {
        throw new InvalidArgumentException('Invalid URL name.');
    }
    $newSlug = uguuAdminPermanentSlug($newInput, $slug);
    $paths = uguuAdminPermanentPaths();
    $db = uguuAdminPermanentDb();
    $stmt = $db->prepare('SELECT filename FROM uguu_permanent WHERE slug = :s');
    $stmt->execute([':s' => $slug]);
    $filename = $stmt->fetchColumn();
    if ($filename === false) {
        throw new OutOfBoundsException('That permanent file is no longer listed.');
    }
    $filename = (string) $filename;
    if (!uguuAdminValidFilename($filename)) {
        throw new RuntimeException('The stored filename is invalid.');
    }
    if ($newSlug === $slug) {
        return ['slug' => $slug, 'url' => uguuAdminPermanentUrl(uguuAdminConfig(), $slug)];
    }

    $oldPath = $paths['dir'] . '/' . $filename;
    $newPath = $paths['dir'] . '/' . $newSlug;
    if (!is_file($oldPath)) {
        throw new OutOfBoundsException('The file is no longer in storage.');
    }
    $stmt = $db->prepare('SELECT 1 FROM uguu_permanent WHERE slug = :s');
    $stmt->execute([':s' => $newSlug]);
    if ($stmt->fetchColumn() !== false || is_file($newPath)) {
        throw new RuntimeException('That URL name is already in use. Pick another.');
    }

    $moved = false;
    try {
        $db->beginTransaction();
        if (!@rename($oldPath, $newPath)) {
            throw new RuntimeException('The file could not be renamed.');
        }
        $moved = true;
        $stmt = $db->prepare('UPDATE uguu_permanent SET slug = :new, filename = :new, updated = :t WHERE slug = :old');
        $stmt->execute([':new' => $newSlug, ':t' => time(), ':old' => $slug]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($moved) {
            @rename($newPath, $oldPath);
        }
        throw $e;
    }
    return ['slug' => $newSlug, 'url' => uguuAdminPermanentUrl(uguuAdminConfig(), $newSlug)];
}

function uguuAdminHandleAjax(): void
{
    if (($_GET['ajax'] ?? '') !== '1') {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        uguuAdminJsonResponse(['success' => false, 'error' => 'POST is required.'], 405);
    }
    if (($_SESSION['uguu_admin_authenticated'] ?? false) !== true) {
        uguuAdminJsonResponse(['success' => false, 'error' => 'Sign in again to continue.'], 401);
    }
    if (!uguuAdminValidCsrf()) {
        uguuAdminJsonResponse(['success' => false, 'error' => 'The session expired. Reload the page and try again.'], 400);
    }

    // Permanent uploads arrive as multipart chunks (the JSON actions below use
    // a JSON body). CSRF is checked above from the posted form field too.
    if (str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data') &&
        (string) ($_POST['action'] ?? '') === 'permanent_chunk') {
        try {
            uguuAdminHandlePermanentChunk();
        } catch (Throwable $e) {
            error_log('Uguu permanent chunk failed: ' . $e->getMessage());
            uguuAdminPermanentError('The chunk could not be processed.', 500);
        }
    }

    $payload = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($payload) || !is_string($payload['action'] ?? null)) {
        uguuAdminJsonResponse(['success' => false, 'error' => 'Invalid request.'], 400);
    }

    if ($payload['action'] === 'preview') {
        $filename = $payload['filename'] ?? null;
        if (!is_string($filename) || !uguuAdminValidFilename($filename)) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'Invalid filename.'], 400);
        }
        try {
            $data = uguuAdminLoadData();
        } catch (Throwable $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'The dashboard could not read Uguu data.'], 500);
        }
        $file = null;
        foreach ($data['files'] as $candidate) {
            if ($candidate['name'] === $filename) {
                $file = $candidate;
                break;
            }
        }
        if ($file === null) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'That file is no longer available.'], 404);
        }
        if (!$file['previewable']) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'Preview is available for text files only.'], 415);
        }
        try {
            $preview = uguuAdminReadPreview($file);
        } catch (RuntimeException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 422);
        }
        uguuAdminJsonResponse([
            'success' => true,
            'filename' => $filename,
            'content' => $preview['content'],
            'truncated' => $preview['truncated'],
        ]);
    }

    if ($payload['action'] === 'delete') {
        $filenames = $payload['filenames'] ?? null;
        $reason = $payload['reason'] ?? '';
        if (!is_string($reason) || strlen($reason) > 2000) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'The removal reason is invalid.'], 400);
        }
        if (!is_array($filenames) || count($filenames) < 1 || count($filenames) > 50) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'Select between 1 and 50 files per request.'], 400);
        }
        foreach ($filenames as $filename) {
            if (!is_string($filename) || !uguuAdminValidFilename($filename)) {
                uguuAdminJsonResponse(['success' => false, 'error' => 'The selection contains an invalid filename.'], 400);
            }
        }
        $deleted = [];
        $failed = [];
        foreach (array_unique($filenames) as $filename) {
            try {
                uguuAdminDeleteUpload($filename, $reason);
                $deleted[] = $filename;
            } catch (PDOException $e) {
                $failed[] = ['filename' => $filename, 'error' => 'Database operation failed.'];
            } catch (OutOfBoundsException $e) {
                $failed[] = ['filename' => $filename, 'error' => $e->getMessage()];
            } catch (RuntimeException $e) {
                $failed[] = ['filename' => $filename, 'error' => $e->getMessage()];
            }
        }
        uguuAdminJsonResponse([
            'success' => count($failed) === 0,
            'deleted' => $deleted,
            'failed' => $failed,
        ]);
    }

    if ($payload['action'] === 'permanent_delete') {
        $slug = (string) ($payload['slug'] ?? '');
        if (!uguuAdminValidSlug($slug)) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'Invalid URL name.'], 400);
        }
        try {
            uguuAdminDeletePermanent($slug);
        } catch (InvalidArgumentException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        } catch (OutOfBoundsException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 404);
        } catch (Throwable $e) {
            error_log('Uguu permanent delete failed: ' . $e->getMessage());
            uguuAdminJsonResponse(['success' => false, 'error' => 'The file could not be deleted.'], 500);
        }
        uguuAdminJsonResponse(['success' => true, 'slug' => $slug]);
    }

    if ($payload['action'] === 'permanent_rename') {
        $slug = (string) ($payload['slug'] ?? '');
        $newSlug = (string) ($payload['new_slug'] ?? '');
        try {
            $result = uguuAdminRenamePermanent($slug, $newSlug);
        } catch (InvalidArgumentException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        } catch (OutOfBoundsException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 404);
        } catch (RuntimeException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            error_log('Uguu permanent rename failed: ' . $e->getMessage());
            uguuAdminJsonResponse(['success' => false, 'error' => 'The URL could not be changed.'], 500);
        }
        uguuAdminJsonResponse(['success' => true] + $result);
    }

    uguuAdminJsonResponse(['success' => false, 'error' => 'Unknown action.'], 400);
}

uguuAdminHandleAjax();

$csrf = uguuAdminCsrf();
$error = '';
$action = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!uguuAdminValidCsrf()) {
        http_response_code(400);
        $error = 'The form expired. Reload and try again.';
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['uguu_admin_csrf'] = bin2hex(random_bytes(32));
        header('Location: /admin.php', true, 303);
        exit;
    } elseif ($action === 'login') {
        if (!uguuAdminLoginAllowed()) {
            http_response_code(429);
            $error = 'Too many attempts. Wait 15 minutes and try again.';
        } elseif (hash_equals($adminPassword, (string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['uguu_admin_authenticated'] = true;
            $_SESSION['uguu_admin_csrf'] = bin2hex(random_bytes(32));
            header('Location: /admin.php', true, 303);
            exit;
        } else {
            http_response_code(401);
            $error = 'Password not accepted.';
        }
    } elseif ($action === 'delete_upload') {
        if (($_SESSION['uguu_admin_authenticated'] ?? false) !== true) {
            http_response_code(403);
            $error = 'Sign in before deleting uploads.';
        } else {
            $filename = (string) ($_POST['filename'] ?? '');
            $reason = $_POST['reason'] ?? '';
            $pending = (string) ($_SESSION['uguu_admin_pending_delete'] ?? '');
            if ($pending === '' || !hash_equals($pending, $filename)) {
                http_response_code(400);
                $error = 'Confirm the file deletion again before continuing.';
            } elseif (!is_string($reason) || strlen($reason) > 2000) {
                http_response_code(400);
                $error = 'The removal reason is invalid.';
            } else {
                try {
                    uguuAdminDeleteUpload($filename, $reason);
                    unset($_SESSION['uguu_admin_pending_delete']);
                    $_SESSION['uguu_admin_notice'] = 'File deleted: ' . $filename;
                    header('Location: /admin.php', true, 303);
                    exit;
                } catch (InvalidArgumentException $e) {
                    http_response_code(400);
                    $error = 'The requested filename is invalid.';
                } catch (PDOException $e) {
                    http_response_code(500);
                    $error = 'The file could not be deleted because the database operation failed.';
                } catch (OutOfBoundsException $e) {
                    http_response_code(409);
                    $error = $e->getMessage();
                } catch (RuntimeException $e) {
                    http_response_code(500);
                    $error = $e->getMessage();
                }
            }
        }
    } elseif ($action === 'confirm_delete') {
        if (($_SESSION['uguu_admin_authenticated'] ?? false) !== true) {
            http_response_code(403);
            $error = 'Sign in before deleting uploads.';
        } else {
            $filename = (string) ($_POST['filename'] ?? '');
            if (!uguuAdminValidFilename($filename)) {
                http_response_code(400);
                $error = 'The requested filename is invalid.';
            } else {
                $_SESSION['uguu_admin_pending_delete'] = $filename;
                header('Location: /admin.php', true, 303);
                exit;
            }
        }
    } elseif ($action === 'cancel_delete') {
        if (($_SESSION['uguu_admin_authenticated'] ?? false) === true) {
            unset($_SESSION['uguu_admin_pending_delete']);
            header('Location: /admin.php', true, 303);
            exit;
        }
        http_response_code(403);
        $error = 'Sign in before managing uploads.';
    }
}

$authenticated = ($_SESSION['uguu_admin_authenticated'] ?? false) === true;
$pendingDelete = $authenticated ? (string) ($_SESSION['uguu_admin_pending_delete'] ?? '') : '';
$success = '';
if ($authenticated && isset($_SESSION['uguu_admin_notice'])) {
    $success = (string) $_SESSION['uguu_admin_notice'];
    unset($_SESSION['uguu_admin_notice']);
}
$uploadedSlug = $_GET['uploaded'] ?? '';
if ($authenticated && is_string($uploadedSlug) && uguuAdminValidSlug($uploadedSlug)) {
    try {
        $uploadedUrl = uguuAdminPermanentUrl(uguuAdminConfig(), $uploadedSlug);
        if ($uploadedUrl !== null) {
            $success = 'Permanent file ready: ' . $uploadedUrl;
        }
    } catch (Throwable $e) {
        // The upload already succeeded; a missing notice is not an error.
    }
}
$csrf = uguuAdminCsrf();
if (!$authenticated) {
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>uguu~ admin</title>
        <link rel="stylesheet" href="/fonts.css">
        <style>
            :root{color-scheme:dark;--bg:#1b1d22;--surface:#272a31;--text:#ece9e1;--muted:#b4b2aa;--border:rgba(236,233,225,.16);--pink:#e18cac}
            *{box-sizing:border-box}body{margin:0;padding:8vh 18px;background:var(--bg);color:var(--text);font:15px/1.5 "Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif}
            main{width:min(100%,390px);margin:auto;padding:26px;border:1px solid var(--border);border-radius:12px;background:var(--surface)}
            h1{margin:0 0 6px;font-size:23px}p{margin:0 0 18px;color:var(--muted)}label{display:block;margin-bottom:6px;font-size:13px;font-weight:600}
            input{width:100%;padding:10px 12px;border:1px solid var(--border);border-radius:7px;background:var(--bg);color:var(--text);font:inherit}
            button{margin-top:14px;padding:9px 14px;border:0;border-radius:7px;background:var(--pink);color:white;font:600 14px "Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif;cursor:pointer}
            .error{margin:0 0 14px;padding:9px 11px;border:1px solid rgba(255,170,161,.3);border-radius:6px;background:rgba(255,170,161,.12);color:#ffaaa1}
            :focus-visible{outline:3px solid #e6a3bd;outline-offset:2px}
        </style>
    </head>
    <body>
    <main>
        <h1>uguu~ admin</h1>
        <p>~dashboard~</p>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= uguuAdminEscape($error) ?></p><?php endif; ?>
        <form method="post" action="/admin.php">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
            <label for="password">Admin Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
            <button type="submit">Sign in</button>
        </form>
    </main>
    </body>
    </html>
    <?php
    exit;
}

try {
    $data = uguuAdminLoadData();
} catch (Throwable $e) {
    http_response_code(500);
    $error = 'The dashboard could not read Uguu’s local database.';
    $data = ['files' => [], 'total_bytes' => 0, 'oldest_expiry' => null, 'ip_activity' => [], 'suspicious_ips' => [], 'tracking_available' => false];
}
$permanentError = '';
try {
    $permanent = uguuAdminLoadPermanent();
} catch (Throwable $e) {
    $permanentError = 'The permanent file list could not be read.';
    $permanent = ['files' => [], 'total_bytes' => 0];
}
$permanentLimitLabel = '512 MiB';
try {
    $permanentLimitLabel = uguuAdminFormatBytes(uguuAdminPermanentMaxBytes());
} catch (Throwable $e) {
    // Keep the default label when config.json is unavailable.
}
uasort($data['ip_activity'], static fn(array $a, array $b): int => count($b) <=> count($a));
$previewFile = null;
$previewContent = '';
$previewTruncated = false;
$previewError = '';
$requestedPreview = $_GET['preview'] ?? '';
if (isset($_GET['preview']) && !is_string($requestedPreview)) {
    $previewError = 'The requested file preview is invalid.';
} elseif (is_string($requestedPreview) && $requestedPreview !== '') {
    foreach ($data['files'] as $file) {
        if ($file['name'] === $requestedPreview) {
            $previewFile = $file;
            break;
        }
    }
    if ($previewFile === null) {
        $previewError = 'That file is no longer available for preview.';
    } elseif (!$previewFile['previewable']) {
        $previewError = 'Preview is available for text files only.';
        $previewFile = null;
    } else {
        try {
            $preview = uguuAdminReadPreview($previewFile);
            $previewContent = $preview['content'];
            $previewTruncated = $preview['truncated'];
        } catch (RuntimeException $e) {
            $previewError = $e->getMessage();
            $previewFile = null;
        }
    }
}
$fileExtensions = [];
foreach ($data['files'] as $file) {
    $extension = strtolower((string) $file['extension']);
    if ($extension !== '') {
        $fileExtensions[$extension] = true;
    }
}
$fileExtensions = array_keys($fileExtensions);
sort($fileExtensions, SORT_NATURAL);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Uguu admin</title>
    <link rel="stylesheet" href="/fonts.css">
    <style>
        :root{color-scheme:dark;--bg:#1b1d22;--surface:#272a31;--raised:#343840;--text:#ece9e1;--muted:#b4b2aa;--border:rgba(236,233,225,.16);--pink:#e18cac;--pink-dark:#f0b0c7;--soft:rgba(225,140,172,.15)}
        *{box-sizing:border-box}body{margin:0;padding:30px 18px 50px;background:var(--bg);color:var(--text);font:14px/1.5 "Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif}
        main{max-width:1440px;margin:auto}header{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:24px}
        h1{margin:0;font-size:26px;letter-spacing:-.03em}header p{margin:3px 0 0;color:var(--muted)}
        button{padding:7px 11px;border:1px solid var(--border);border-radius:6px;background:var(--surface);color:var(--text);font:inherit;cursor:pointer}
        button:hover{border-color:var(--pink);color:var(--pink-dark)}:focus-visible{outline:3px solid #e6a3bd;outline-offset:2px}
        .delete-button{border-color:var(--pink);color:var(--pink-dark)}.delete-button:hover{background:var(--soft)}
        .confirm-actions{display:flex;align-items:center;gap:8px}.confirm-actions form,.delete-form{margin:0}
        .file-actions{display:flex;align-items:center;gap:10px}.preview-link{color:var(--pink-dark);font-weight:600}
        .preview-box{max-width:100%;margin:14px 0;padding:14px;border:1px solid var(--border);border-radius:9px;background:var(--raised)}
        pre,code,kbd,samp{font-family:"UD Digi Kyokasho N-R","Courier New",Courier,monospace}
        .preview-heading{display:flex;justify-content:space-between;gap:12px}.preview-box pre{max-height:24rem;margin:10px 0 0;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:12px/1.5 "UD Digi Kyokasho N-R","Courier New",Courier,monospace}
        .toolbar{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:14px;margin:12px 0;padding:14px;border:1px solid var(--border);border-radius:9px;background:var(--surface)}
        .filters,.selection-tools{display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px}
        .control-label{display:grid;gap:5px;color:var(--muted);font-size:12px;font-weight:600}
        .control-label input,.control-label select{min-width:190px;padding:9px 10px;border:1px solid var(--border);border-radius:6px;background:var(--surface);color:var(--text);font:inherit}
        .reason-label{display:grid;gap:5px;margin-top:12px;color:var(--muted);font-size:12px;font-weight:600}
        .reason-label textarea{width:100%;padding:9px 10px;border:1px solid var(--border);border-radius:6px;background:var(--surface);color:var(--text);font:inherit;resize:vertical}
        .control-label select{min-width:145px}.selection-tools label{display:flex;align-items:center;gap:7px;font-size:13px}
        .selection-tools input[type=checkbox],.row-select{width:16px;height:16px;accent-color:var(--pink)}
        .selection-count,.filter-summary{color:var(--muted);font-size:12px}.filter-summary{flex-basis:100%;margin:0}
        .selection-tools button:disabled{opacity:.45;cursor:not-allowed}
        .admin-status{margin:12px 0;padding:10px 12px;border:1px solid var(--border);border-radius:7px;background:var(--surface)}
        .admin-status[data-kind=error]{border-color:rgba(255,170,161,.45);background:rgba(255,170,161,.12);color:#ffaaa1}
        .admin-status[data-kind=success]{border-color:rgba(143,210,164,.4);background:rgba(143,210,164,.12);color:#a7e0b5}
        [hidden]{display:none!important}
        .delete-dialog{width:min(92vw,440px);padding:0;border:1px solid var(--border);border-radius:12px;background:var(--surface);color:var(--text);box-shadow:0 20px 70px #17171355}
        .delete-dialog::backdrop{background:#17171388}.dialog-content{padding:22px}.dialog-content h2{margin-bottom:8px}
        .dialog-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:18px}.dialog-actions button:disabled{opacity:.55;cursor:wait}
        .stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:18px}
        .card,.panel{border:1px solid var(--border);border-radius:10px;background:var(--surface)}.card{padding:16px}
        .label{color:var(--muted);font-size:12px}.value{margin-top:5px;font-size:22px;font-weight:650;letter-spacing:-.02em}.panel{margin-top:14px;padding:16px 18px}
        h2{margin:0 0 12px;font-size:16px}.note{margin:0 0 12px;color:var(--muted);font-size:12px}
        .notice{margin-bottom:14px;padding:10px 12px;border:1px solid rgba(225,140,172,.3);border-radius:7px;background:var(--soft);color:var(--pink-dark)}
        .table-wrap{overflow:auto;max-height:75vh;border:1px solid var(--border);border-radius:9px;background:var(--surface)}
        table{width:100%;border-collapse:collapse;text-align:left}th,td{padding:9px 10px;border-top:1px solid var(--border);white-space:nowrap}
        th{position:sticky;top:0;z-index:1;background:var(--surface);color:var(--muted);font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em}
        tbody tr[data-file-row]:hover{background:var(--soft)}td:nth-child(2){max-width:300px;overflow:hidden;text-overflow:ellipsis}
        .file-url{min-width:220px;white-space:normal;overflow-wrap:anywhere}.file-url a{color:var(--pink-dark)}
        .flag{display:inline-block;padding:2px 7px;border-radius:99px;background:var(--soft);color:var(--pink-dark);font-size:11px}
        .empty{color:var(--muted);font-size:13px}.logout{margin:0}.logout button{font-size:12px}
         .permanent-upload{display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px;margin-bottom:12px}
         .permanent-upload .control-label{flex:1 1 220px}
         .permanent-upload .control-label input{width:100%;min-width:0}
         .upload-meter{height:8px;margin:0 0 10px;border-radius:99px;background:var(--raised);overflow:hidden}
         .upload-bar{width:0;height:100%;background:var(--pink);transition:width .18s linear}
         #permanent-upload-status[data-kind=error]{color:#ffaaa1}#permanent-upload-status[data-kind=success]{color:#a7e0b5}
         .permanent-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
         .rename-form{display:flex;align-items:center;gap:6px;margin:0}
         .rename-input{width:170px;min-width:0;padding:6px 8px;border:1px solid var(--border);border-radius:6px;background:var(--surface);color:var(--text);font:inherit}
         .copy-link{font-size:12px}
        @media(max-width:760px){.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.card{padding:12px}.value{font-size:18px}}
        @media(max-width:560px){body{padding:20px 10px 36px}.toolbar{align-items:stretch}.filters,.selection-tools{width:100%}.control-label{flex:1}.control-label input,.control-label select{min-width:0;width:100%}.selection-tools{justify-content:space-between}.panel{padding:13px}.value{font-size:16px}}
    </style>
</head>
<body>
<main id="admin-app" data-csrf="<?= uguuAdminEscape($csrf) ?>">
    <header>
        <div><h1>Uguu admin</h1><p>Private overview · timestamps in UTC</p></div>
        <form class="logout" method="post" action="/admin.php">
            <input type="hidden" name="action" value="logout">
            <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
            <button type="submit">Sign out</button>
        </form>
    </header>
    <?php if ($error !== ''): ?><div class="notice" role="alert"><?= uguuAdminEscape($error) ?></div><?php endif; ?>
    <?php if ($permanentError !== ''): ?><div class="notice" role="alert"><?= uguuAdminEscape($permanentError) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="notice" role="status"><?= uguuAdminEscape($success) ?></div><?php endif; ?>
    <?php if ($previewError !== ''): ?><div class="notice" role="alert"><?= uguuAdminEscape($previewError) ?></div><?php endif; ?>
    <div id="admin-status" class="admin-status" role="status" aria-live="polite" hidden></div>
    <?php if (!$data['tracking_available']): ?>
        <div class="notice">Upload metadata is available only for uploads made after this dashboard was installed. Older uploads may show unavailable original names, client MIME types, and IPs. Recorded metadata is removed when its file is deleted or expires.</div>
    <?php endif; ?>
    <?php if ($pendingDelete !== ''): ?>
        <section class="panel" aria-labelledby="delete-confirm-title">
            <h2 id="delete-confirm-title">Confirm permanent deletion</h2>
            <p>Delete <strong><?= uguuAdminEscape($pendingDelete) ?></strong> and its stored metadata? This cannot be undone.</p>
            <div class="confirm-actions">
                <form method="post" action="/admin.php">
                    <input type="hidden" name="action" value="delete_upload">
                    <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
                    <input type="hidden" name="filename" value="<?= uguuAdminEscape($pendingDelete) ?>">
                    <label class="reason-label" for="single-delete-reason">Public removal reason (optional)
                        <textarea id="single-delete-reason" name="reason" maxlength="500" rows="3" placeholder="Shown to anyone opening the old file link"></textarea>
                    </label>
                    <button class="delete-button" type="submit">Delete permanently</button>
                </form>
                <form method="post" action="/admin.php">
                    <input type="hidden" name="action" value="cancel_delete">
                    <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
                    <button type="submit">Cancel</button>
                </form>
            </div>
        </section>
    <?php endif; ?>
    <section class="stats" aria-label="Upload statistics">
        <div class="card"><div class="label">Files stored</div><div class="value" id="files-count"><?= number_format(count($data['files'])) ?></div></div>
        <div class="card"><div class="label">Storage used</div><div class="value" id="storage-used" data-bytes="<?= (int) $data['total_bytes'] ?>"><?= uguuAdminEscape(uguuAdminFormatBytes($data['total_bytes'])) ?></div></div>
        <div class="card"><div class="label">Oldest expiry</div><div class="value" id="oldest-expiry" data-expiry="<?= $data['oldest_expiry'] !== null ? (int) $data['oldest_expiry'] : '' ?>" style="font-size:15px"><?= uguuAdminEscape(uguuAdminDate($data['oldest_expiry'])) ?></div></div>
        <div class="card"><div class="label">Possible upload bursts</div><div class="value" id="suspicious-count"><?= number_format(count($data['suspicious_ips'])) ?></div></div>
    </section>
    <section class="panel" id="permanent">
        <h2>Permanent files (<span id="permanent-count"><?= number_format(count($permanent['files'])) ?></span> · <span id="permanent-size" data-bytes="<?= (int) $permanent['total_bytes'] ?>"><?= uguuAdminEscape(uguuAdminFormatBytes($permanent['total_bytes'])) ?></span>)</h2>
        <p class="note">Admin-only uploads that never expire, served at <code>/wave/files/&lt;name&gt;</code>. Images, audio, video, PDF and plain text open inline; other types download. Anyone with a link can open the file.</p>
        <form id="permanent-upload" class="permanent-upload" enctype="multipart/form-data">
            <label class="control-label" for="permanent-file">File · up to <?= uguuAdminEscape($permanentLimitLabel) ?>
                <input id="permanent-file" name="file" type="file" required>
            </label>
            <label class="control-label" for="permanent-slug">URL name (optional)
                <input id="permanent-slug" name="slug" type="text" maxlength="120" autocomplete="off" spellcheck="false" placeholder="myfile → myfile.ext">
            </label>
            <button id="permanent-upload-button" type="submit">Upload permanently</button>
        </form>
        <div class="upload-meter" id="permanent-meter" hidden><div class="upload-bar" id="permanent-bar"></div></div>
        <p id="permanent-upload-status" class="note" role="status" aria-live="polite"></p>
        <?php if ($permanent['files']): ?>
        <div id="permanent-table-wrap" class="table-wrap"><table>
            <thead><tr><th>Public URL</th><th>Original filename</th><th>Type</th><th>Size</th><th>Uploaded</th><th>Actions</th></tr></thead>
            <tbody><?php foreach ($permanent['files'] as $file): ?>
                <tr data-permanent-row data-slug="<?= uguuAdminEscape($file['slug']) ?>" data-size="<?= (int) $file['size'] ?>">
                    <td class="file-url"><a data-permanent-link href="<?= uguuAdminEscape($file['url'] ?? '') ?>" target="_blank" rel="noopener noreferrer"><?= uguuAdminEscape($file['url'] ?? 'Unavailable') ?></a></td>
                    <td title="<?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : $file['slug']) ?>"><?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : $file['slug']) ?></td>
                    <td title="<?= uguuAdminEscape($file['mime']) ?>"><?= uguuAdminEscape($file['category']) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminFormatBytes($file['size'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['uploaded'])) ?></td>
                    <td>
                        <div class="permanent-actions">
                            <button class="copy-link" type="button" data-url="<?= uguuAdminEscape($file['url'] ?? '') ?>">Copy link</button>
                            <form class="rename-form" data-slug="<?= uguuAdminEscape($file['slug']) ?>">
                                <input class="rename-input" name="new_slug" value="<?= uguuAdminEscape($file['slug']) ?>" maxlength="160" aria-label="New URL name for <?= uguuAdminEscape($file['slug']) ?>" spellcheck="false">
                                <button type="submit">Rename</button>
                            </form>
                            <button class="delete-button permanent-delete" type="button" data-slug="<?= uguuAdminEscape($file['slug']) ?>">Delete</button>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <p id="permanent-empty" class="empty" <?= $permanent['files'] ? 'hidden' : '' ?>>No permanent files yet.</p>
    </section>
    <section class="panel">
        <h2>Active uploads (<span id="active-upload-count"><?= number_format(count($data['files'])) ?></span>)</h2>
        <p class="note">Public file links open the stored file. The reported MIME type comes from the uploader; detected MIME is read from the stored content.</p>
        <div class="toolbar" aria-label="Upload filters and selection">
            <div class="filters">
                <label class="control-label" for="upload-search">Search
                    <input id="upload-search" type="search" placeholder="Search filenames or MIME type" autocomplete="off">
                </label>
                <label class="control-label" for="file-type-filter">File type
                    <select id="file-type-filter">
                        <option value="all">All file types</option>
                        <option value="text">Text</option>
                        <option value="image">Images</option>
                        <option value="video">Video</option>
                        <option value="audio">Audio</option>
                        <option value="document">Documents</option>
                        <option value="archive">Archives</option>
                        <option value="other">Other / unknown</option>
                        <?php if ($fileExtensions): ?><optgroup label="Exact extension">
                            <?php foreach ($fileExtensions as $extension): ?>
                                <option value="<?= uguuAdminEscape('ext:' . $extension) ?>">.<?= uguuAdminEscape($extension) ?></option>
                            <?php endforeach; ?>
                        </optgroup><?php endif; ?>
                    </select>
                </label>
            </div>
            <div class="selection-tools">
                <label><input id="select-visible" type="checkbox"> Select visible</label>
                <span id="selection-count" class="selection-count" aria-live="polite">0 selected</span>
                <button id="delete-selected" class="delete-button" type="button" disabled>Delete selected</button>
            </div>
            <p id="filter-summary" class="filter-summary" aria-live="polite"></p>
        </div>
        <section id="preview-panel" class="preview-box" data-preview-name="<?= uguuAdminEscape($previewFile['name'] ?? '') ?>" <?= $previewFile === null ? 'hidden' : '' ?>>
            <div class="preview-heading">
                <strong id="preview-title"><?= $previewFile !== null ? 'Text preview: ' . uguuAdminEscape($previewFile['original_name'] !== '' ? $previewFile['original_name'] : $previewFile['name']) : '' ?></strong>
                <a id="close-preview" href="/admin.php">Close preview</a>
            </div>
            <p id="preview-truncated" class="note" <?= $previewTruncated ? '' : 'hidden' ?>>Showing the first 8 KiB.</p>
            <pre id="preview-content"><?= uguuAdminEscape($previewContent) ?></pre>
        </section>
        <?php if ($data['files']): ?>
        <div id="file-table-wrap" class="table-wrap"><table>
            <thead><tr><th>Select</th><th>Original filename</th><th>Stored filename</th><th>Public URL</th><th>Extension</th><th>Size</th><th>Uploaded</th><th>File modified</th><th>Expires</th><th>Uploader IP</th><th>Reported MIME</th><th>Detected MIME</th><th>Actions</th></tr></thead>
            <tbody><?php foreach ($data['files'] as $file): ?>
                <tr data-file-row data-filename="<?= uguuAdminEscape($file['name']) ?>" data-original-name="<?= uguuAdminEscape($file['original_name']) ?>" data-file-type="<?= uguuAdminEscape($file['category']) ?>" data-file-extension="<?= uguuAdminEscape(strtolower((string) $file['extension'])) ?>" data-size="<?= (int) $file['size'] ?>" data-uploaded="<?= (int) $file['uploaded'] ?>" data-expires="<?= (int) $file['expires'] ?>" data-ip="<?= uguuAdminEscape($file['ip']) ?>" data-search="<?= uguuAdminEscape($file['original_name'] . ' ' . $file['name'] . ' ' . $file['detected_mime'] . ' ' . $file['client_mime']) ?>">
                    <td><input class="row-select" type="checkbox" value="<?= uguuAdminEscape($file['name']) ?>" aria-label="Select <?= uguuAdminEscape($file['name']) ?>"></td>
                    <td title="<?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : 'Not recorded for this upload') ?>"><?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : 'Not recorded') ?></td>
                    <td title="<?= uguuAdminEscape($file['name']) ?>"><?= uguuAdminEscape($file['name']) ?></td>
                    <td class="file-url"><?php if ($file['url'] !== null): ?><a href="<?= uguuAdminEscape($file['url']) ?>" target="_blank" rel="noopener noreferrer"><?= uguuAdminEscape($file['url']) ?></a><?php else: ?>Unavailable<?php endif; ?></td>
                    <td><?= uguuAdminEscape($file['extension'] !== '' ? $file['extension'] : 'None') ?></td>
                    <td><?= uguuAdminEscape(uguuAdminFormatBytes($file['size'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['uploaded'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['modified'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['expires'])) ?></td>
                    <td><?= uguuAdminEscape($file['ip']) ?></td>
                    <td><?= uguuAdminEscape($file['client_mime'] !== '' ? $file['client_mime'] : 'Not recorded') ?></td>
                    <td><?= uguuAdminEscape($file['detected_mime'] !== '' ? $file['detected_mime'] : 'Unknown') ?></td>
                    <td>
                        <div class="file-actions">
                            <?php if ($file['previewable']): ?><a class="preview-link" data-preview-link data-filename="<?= uguuAdminEscape($file['name']) ?>" href="/admin.php?preview=<?= rawurlencode($file['name']) ?>">Preview</a><?php endif; ?>
                            <form class="delete-form" method="post" action="/admin.php">
                                <input type="hidden" name="action" value="confirm_delete">
                                <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
                                <input type="hidden" name="filename" value="<?= uguuAdminEscape($file['name']) ?>">
                                <button class="delete-button" type="submit" aria-label="Delete <?= uguuAdminEscape($file['name']) ?>">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <p id="empty-files" class="empty" <?= $data['files'] ? 'hidden' : '' ?>>No active uploads found.</p>
        <p id="filter-empty" class="empty" hidden>No uploads match these filters.</p>
    </section>
    <section class="panel">
        <h2>Uploader IP activity</h2>
        <p class="note">Possible burst means at least 10 active uploads from one IP in a 15-minute window. It’s a review hint, not a verdict.</p>
        <?php if ($data['ip_activity']): ?>
        <div id="ip-table-wrap" class="table-wrap"><table>
            <thead><tr><th>IP address</th><th>Active files</th><th>Activity</th></tr></thead>
            <tbody id="ip-activity-body"><?php foreach ($data['ip_activity'] as $ip => $timestamps): ?>
                <tr data-ip-row data-ip="<?= uguuAdminEscape((string) $ip) ?>">
                    <td><?= uguuAdminEscape((string) $ip) ?></td>
                    <td data-ip-count="<?= count($timestamps) ?>"><?= number_format(count($timestamps)) ?></td>
                    <td><span data-ip-activity class="<?= isset($data['suspicious_ips'][$ip]) ? 'flag' : '' ?>"><?= isset($data['suspicious_ips'][$ip]) ? 'possible burst' : 'normal' ?></span></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <p id="ip-empty" class="empty" <?= $data['ip_activity'] ? 'hidden' : '' ?>>No IP history recorded yet.</p>
    </section>
</main>
    <dialog id="delete-dialog" class="delete-dialog" aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-description">
        <div class="dialog-content">
            <h2 id="delete-dialog-title">Delete selected uploads?</h2>
            <p id="delete-dialog-description">This permanently removes the selected files and their metadata. The reason is shown publicly on old file links.</p>
            <p><strong id="delete-dialog-count">0</strong> selected</p>
            <label class="reason-label" for="bulk-delete-reason">Public removal reason (optional)
                <textarea id="bulk-delete-reason" maxlength="500" rows="3" placeholder="Shown to anyone opening the old file links"></textarea>
            </label>
            <div class="dialog-actions">
                <button id="cancel-delete" type="button">Cancel</button>
                <button id="confirm-delete" class="delete-button" type="button">Delete permanently</button>
            </div>
        </div>
    </dialog>
    <script nonce="<?= uguuAdminEscape($scriptNonce) ?>">
    (() => {
        const app = document.getElementById('admin-app');
        if (!app) return;

        const csrf = app.dataset.csrf;
        const rows = () => Array.from(document.querySelectorAll('[data-file-row]'));
        const searchInput = document.getElementById('upload-search');
        const typeFilter = document.getElementById('file-type-filter');
        const selectVisible = document.getElementById('select-visible');
        const selectionCount = document.getElementById('selection-count');
        const deleteSelected = document.getElementById('delete-selected');
        const filterSummary = document.getElementById('filter-summary');
        const filterEmpty = document.getElementById('filter-empty');
        const emptyFiles = document.getElementById('empty-files');
        const tableWrap = document.getElementById('file-table-wrap');
        const ipTableWrap = document.getElementById('ip-table-wrap');
        const ipActivityBody = document.getElementById('ip-activity-body');
        const ipEmpty = document.getElementById('ip-empty');
        const status = document.getElementById('admin-status');
        const previewPanel = document.getElementById('preview-panel');
        const previewTitle = document.getElementById('preview-title');
        const previewContent = document.getElementById('preview-content');
        const previewTruncated = document.getElementById('preview-truncated');
        const dialog = document.getElementById('delete-dialog');
        const dialogCount = document.getElementById('delete-dialog-count');
        const dialogDescription = document.getElementById('delete-dialog-description');
        const removalReason = document.getElementById('bulk-delete-reason');
        const confirmDelete = document.getElementById('confirm-delete');
        const cancelDelete = document.getElementById('cancel-delete');
        let pendingNames = [];
        let busy = false;
        let previewRequest = 0;

        const permanentForm = document.getElementById('permanent-upload');
        const permanentFile = document.getElementById('permanent-file');
        const permanentSlug = document.getElementById('permanent-slug');
        const permanentButton = document.getElementById('permanent-upload-button');
        const permanentStatus = document.getElementById('permanent-upload-status');
        const permanentMeter = document.getElementById('permanent-meter');
        const permanentBar = document.getElementById('permanent-bar');
        const permanentCount = document.getElementById('permanent-count');
        const permanentSize = document.getElementById('permanent-size');
        const permanentEmpty = document.getElementById('permanent-empty');
        const WAVE_MAX = 512 * 1024 * 1024;
        const WAVE_CHUNK = 90 * 1024 * 1024;
        const permanentRows = () => Array.from(document.querySelectorAll('[data-permanent-row]'));

        const setPermanentStatus = (message, kind) => {
            if (!permanentStatus) return;
            permanentStatus.textContent = message;
            permanentStatus.dataset.kind = kind || '';
        };

        const updatePermanentStats = () => {
            if (!permanentCount) return;
            const rows = permanentRows();
            const bytes = rows.reduce((total, row) => total + Number(row.dataset.size || 0), 0);
            permanentCount.textContent = rows.length.toLocaleString();
            permanentSize.textContent = formatBytes(bytes);
            permanentSize.dataset.bytes = String(bytes);
            if (permanentEmpty) permanentEmpty.hidden = rows.length !== 0;
            const wrap = document.getElementById('permanent-table-wrap');
            if (wrap) wrap.hidden = rows.length === 0;
        };

        const showStatus = (kind, message) => {
            status.dataset.kind = kind;
            status.textContent = message;
            status.hidden = false;
        };

        const selectedBoxes = () => Array.from(document.querySelectorAll('.row-select:checked'));
        const updateSelection = () => {
            const selected = selectedBoxes().length;
            const visibleBoxes = rows().filter((row) => !row.hidden).map((row) => row.querySelector('.row-select'));
            const visibleSelected = visibleBoxes.filter((box) => box && box.checked).length;
            selectionCount.textContent = `${selected} selected`;
            deleteSelected.disabled = selected === 0 || busy;
            selectVisible.checked = visibleBoxes.length > 0 && visibleSelected === visibleBoxes.length;
            selectVisible.indeterminate = visibleSelected > 0 && visibleSelected < visibleBoxes.length;
        };

        const closePreview = () => {
            previewRequest++;
            previewPanel.hidden = true;
            previewPanel.dataset.previewName = '';
            previewTitle.textContent = '';
            previewContent.textContent = '';
            previewTruncated.hidden = true;
        };

        const applyFilters = () => {
            const query = searchInput.value.trim().toLocaleLowerCase();
            const category = typeFilter.value;
            const allRows = rows();
            let visible = 0;
            allRows.forEach((row) => {
                const typeMatches = category === 'all'
                    || (category.startsWith('ext:') ? row.dataset.fileExtension === category.slice(4) : row.dataset.fileType === category);
                const matches = typeMatches
                    && (!query || row.dataset.search.toLocaleLowerCase().includes(query));
                row.hidden = !matches;
                if (matches) visible++;
            });
            if (tableWrap) tableWrap.hidden = allRows.length === 0;
            emptyFiles.hidden = allRows.length !== 0;
            filterEmpty.hidden = visible !== 0 || allRows.length === 0;
            filterSummary.textContent = `Showing ${visible} of ${allRows.length} uploads · selections stay when filters change`;
            if (previewPanel.dataset.previewName) {
                const previewRow = allRows.find((row) => row.dataset.filename === previewPanel.dataset.previewName);
                if (!previewRow || previewRow.hidden) closePreview();
            }
            updateSelection();
        };

        const formatBytes = (bytes) => {
            const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
            let size = Math.max(0, bytes);
            let power = 0;
            while (size >= 1024 && power < units.length - 1) {
                size /= 1024;
                power++;
            }
            const value = power === 0
                ? Math.round(size).toLocaleString()
                : size.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1});
            return `${value} ${units[power]}`;
        };

        const formatUtc = (seconds) => {
            if (!seconds) return 'Unknown';
            const date = new Date(seconds * 1000);
            const pad = (value) => String(value).padStart(2, '0');
            return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())} ${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())} UTC`;
        };

        const updateStats = () => {
            const allRows = rows();
            const totalBytes = allRows.reduce((total, row) => total + Number(row.dataset.size || 0), 0);
            let oldest = null;
            const activity = new Map();
            allRows.forEach((row) => {
                const expires = Number(row.dataset.expires || 0);
                if (expires > 0 && (oldest === null || expires < oldest)) oldest = expires;
                const ip = row.dataset.ip;
                if (ip && ip !== 'unknown') {
                    if (!activity.has(ip)) activity.set(ip, []);
                    activity.get(ip).push(Number(row.dataset.uploaded || 0));
                }
            });
            const suspicious = new Set();
            activity.forEach((timestamps, ip) => {
                timestamps.sort((a, b) => a - b);
                let left = 0;
                timestamps.forEach((timestamp, right) => {
                    while (timestamp - timestamps[left] > 900) left++;
                    if (right - left + 1 >= 10) suspicious.add(ip);
                });
            });
            document.getElementById('files-count').textContent = allRows.length.toLocaleString();
            document.getElementById('active-upload-count').textContent = allRows.length.toLocaleString();
            document.getElementById('storage-used').textContent = formatBytes(totalBytes);
            document.getElementById('storage-used').dataset.bytes = String(totalBytes);
            document.getElementById('oldest-expiry').textContent = formatUtc(oldest);
            document.getElementById('oldest-expiry').dataset.expiry = oldest === null ? '' : String(oldest);
            document.getElementById('suspicious-count').textContent = suspicious.size.toLocaleString();
            if (ipActivityBody) {
                Array.from(ipActivityBody.querySelectorAll('[data-ip-row]')).forEach((row) => {
                    const timestamps = activity.get(row.dataset.ip);
                    if (!timestamps) {
                        row.remove();
                        return;
                    }
                    const countCell = row.querySelector('[data-ip-count]');
                    countCell.dataset.ipCount = String(timestamps.length);
                    countCell.textContent = timestamps.length.toLocaleString();
                    const badge = row.querySelector('[data-ip-activity]');
                    const isSuspicious = suspicious.has(row.dataset.ip);
                    badge.textContent = isSuspicious ? 'possible burst' : 'normal';
                    badge.classList.toggle('flag', isSuspicious);
                });
                Array.from(ipActivityBody.querySelectorAll('[data-ip-row]'))
                    .sort((a, b) => Number(b.querySelector('[data-ip-count]').dataset.ipCount) - Number(a.querySelector('[data-ip-count]').dataset.ipCount))
                    .forEach((row) => ipActivityBody.appendChild(row));
            }
            if (ipTableWrap) ipTableWrap.hidden = activity.size === 0;
            ipEmpty.hidden = activity.size !== 0;
        };

        const openDeleteDialog = (filenames) => {
            pendingNames = Array.from(new Set(filenames));
            if (!pendingNames.length) return;
            dialogCount.textContent = pendingNames.length.toLocaleString();
            dialogDescription.textContent = 'This permanently removes the selected files and their metadata. The reason is shown publicly on old file links.';
            removalReason.value = '';
            dialog.showModal();
        };

        const removeRows = (filenames) => {
            filenames.forEach((filename) => {
                const row = rows().find((candidate) => candidate.dataset.filename === filename);
                if (row) row.remove();
                if (previewPanel.dataset.previewName === filename) closePreview();
            });
            updateStats();
            applyFilters();
        };

        const requestJson = async (payload) => {
            const response = await fetch('/admin.php?ajax=1', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
                body: JSON.stringify(payload)
            });
            let data;
            try {
                data = await response.json();
            } catch {
                throw new Error('The server returned an invalid response.');
            }
            if (!data || typeof data !== 'object') {
                throw new Error('The server returned an invalid response.');
            }
            if (!response.ok || (!data.success && !Array.isArray(data.deleted))) {
                throw new Error(data.error || 'The request could not be completed.');
            }
            return data;
        };

        const deletePending = async () => {
            if (busy || !pendingNames.length) return;
            busy = true;
            const reason = removalReason.value;
            confirmDelete.disabled = true;
            cancelDelete.disabled = true;
            removalReason.disabled = true;
            updateSelection();
            const deleted = [];
            const failed = [];
            let requestError = '';
            for (let i = 0; i < pendingNames.length; i += 25) {
                dialogDescription.textContent = `Deleting ${Math.min(i + 25, pendingNames.length)} of ${pendingNames.length} uploads…`;
                try {
                    const result = await requestJson({
                        action: 'delete',
                        filenames: pendingNames.slice(i, i + 25),
                        reason
                    });
                    deleted.push(...result.deleted);
                    failed.push(...result.failed);
                    removeRows(result.deleted);
                } catch (error) {
                    requestError = error instanceof Error ? error.message : 'The request could not be completed.';
                    break;
                }
            }
            dialog.close();
            pendingNames = [];
            busy = false;
            confirmDelete.disabled = false;
            cancelDelete.disabled = false;
            removalReason.disabled = false;
            updateSelection();
            if (requestError) {
                showStatus('error', `${requestError} ${deleted.length} file(s) were deleted before the error.`);
            } else if (failed.length) {
                const details = failed.slice(0, 3).map((item) => `${item.filename}: ${item.error}`).join(' · ');
                showStatus('error', `${deleted.length} deleted; ${failed.length} could not be deleted. ${details}`);
            } else {
                showStatus('success', `${deleted.length} file(s) deleted from storage. Previously cached copies may remain until purged or expired.`);
            }
        };

        const showPreview = async (filename, originalName) => {
            const requestId = ++previewRequest;
            previewPanel.hidden = false;
            previewPanel.dataset.previewName = filename;
            previewTitle.textContent = `Text preview: ${originalName || filename}`;
            previewContent.textContent = 'Loading preview…';
            previewTruncated.hidden = true;
            try {
                const result = await requestJson({action: 'preview', filename});
                if (requestId !== previewRequest) return;
                previewContent.textContent = result.content;
                previewTruncated.hidden = !result.truncated;
                previewPanel.scrollIntoView({behavior: 'smooth', block: 'nearest'});
            } catch (error) {
                if (requestId !== previewRequest) return;
                closePreview();
                showStatus('error', error instanceof Error ? error.message : 'The preview could not be loaded.');
            }
        };

        const sendChunk = (formData, onProgress) => new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', '/admin.php?ajax=1', true);
            xhr.withCredentials = true;
            xhr.upload.addEventListener('progress', (event) => {
                if (event.lengthComputable) onProgress(event.loaded);
            });
            xhr.addEventListener('load', () => {
                let data;
                try {
                    data = JSON.parse(xhr.responseText);
                } catch {
                    reject(new Error('The server returned an invalid response.'));
                    return;
                }
                if (xhr.status < 200 || xhr.status >= 300 || !data || data.success !== true) {
                    reject(new Error((data && data.error) || 'The chunk could not be uploaded.'));
                    return;
                }
                resolve(data);
            });
            xhr.addEventListener('error', () => reject(new Error('The network connection failed.')));
            xhr.send(formData);
        });

        if (permanentForm && permanentFile && permanentSlug && permanentButton) {
            permanentForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const file = permanentFile.files && permanentFile.files[0];
                if (!file) return;
                if (file.size > WAVE_MAX) {
                    setPermanentStatus('That file is larger than the permanent upload limit.', 'error');
                    return;
                }
                permanentButton.disabled = true;
                if (permanentMeter) permanentMeter.hidden = false;
                if (permanentBar) permanentBar.style.width = '0%';
                const total = Math.max(1, Math.ceil(file.size / WAVE_CHUNK));
                const random = new Uint8Array(16);
                crypto.getRandomValues(random);
                const id = Array.from(random, (byte) => byte.toString(16).padStart(2, '0')).join('');
                const chosenSlug = permanentSlug.value.trim();
                let done = 0;
                try {
                    for (let index = 0; index < total; index++) {
                        const start = index * WAVE_CHUNK;
                        const blob = file.slice(start, Math.min(file.size, start + WAVE_CHUNK));
                        const form = new FormData();
                        form.append('action', 'permanent_chunk');
                        form.append('csrf', csrf);
                        form.append('uguu_wave_chunk', JSON.stringify({
                            id: id,
                            index: index,
                            total: total,
                            size: file.size,
                            name: file.name,
                            type: file.type || 'application/octet-stream',
                            slug: chosenSlug
                        }));
                        form.append('file', blob, file.name);
                        const label = `Uploading ${index + 1} of ${total}…`;
                        setPermanentStatus(label, '');
                        const result = await sendChunk(form, (loaded) => {
                            const percent = Math.min(100, ((done + loaded) / file.size) * 100);
                            if (permanentBar) permanentBar.style.width = percent.toFixed(1) + '%';
                            setPermanentStatus(`${label} ${percent.toFixed(0)}%`, '');
                        });
                        done += blob.size;
                        if (permanentBar) permanentBar.style.width = Math.min(100, (done / file.size) * 100).toFixed(1) + '%';
                        if (index === total - 1 && result.url) {
                            setPermanentStatus('Uploaded. Opening the file list…', 'success');
                            window.location.href = '/admin.php?uploaded=' + encodeURIComponent(result.slug) + '#permanent';
                            return;
                        }
                    }
                } catch (error) {
                    setPermanentStatus(error instanceof Error ? error.message : 'The upload failed.', 'error');
                    if (permanentMeter) permanentMeter.hidden = true;
                } finally {
                    permanentButton.disabled = false;
                }
            });
        }

        document.addEventListener('click', async (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target) return;
            const copy = target.closest('.copy-link');
            if (copy) {
                const url = copy.dataset.url || '';
                try {
                    await navigator.clipboard.writeText(url);
                    setPermanentStatus('Link copied to the clipboard.', 'success');
                } catch {
                    setPermanentStatus(url, 'success');
                }
                return;
            }
            const remove = target.closest('.permanent-delete');
            if (remove) {
                const slug = remove.dataset.slug || '';
                if (!window.confirm(`Delete /wave/files/${slug}? The link stops working immediately.`)) return;
                remove.disabled = true;
                try {
                    await requestJson({action: 'permanent_delete', slug: slug});
                    const row = permanentRows().find((candidate) => candidate.dataset.slug === slug);
                    if (row) row.remove();
                    updatePermanentStats();
                    setPermanentStatus('Permanent file deleted.', 'success');
                } catch (error) {
                    remove.disabled = false;
                    setPermanentStatus(error instanceof Error ? error.message : 'The file could not be deleted.', 'error');
                }
            }
        });

        document.addEventListener('submit', async (event) => {
            const form = event.target instanceof HTMLFormElement ? event.target : null;
            if (!form || !form.matches('.rename-form')) return;
            event.preventDefault();
            const slug = form.dataset.slug || '';
            const input = form.querySelector('.rename-input');
            const newSlug = input ? input.value.trim() : '';
            if (!newSlug) return;
            const button = form.querySelector('button');
            if (button) button.disabled = true;
            try {
                const result = await requestJson({action: 'permanent_rename', slug: slug, new_slug: newSlug});
                const row = permanentRows().find((candidate) => candidate.dataset.slug === slug);
                if (row) {
                    row.dataset.slug = result.slug;
                    form.dataset.slug = result.slug;
                    if (input) input.value = result.slug;
                    const del = row.querySelector('.permanent-delete');
                    if (del) del.dataset.slug = result.slug;
                    const link = row.querySelector('[data-permanent-link]');
                    if (link) {
                        link.href = result.url;
                        link.textContent = result.url;
                    }
                    const copy = row.querySelector('.copy-link');
                    if (copy) copy.dataset.url = result.url;
                }
                setPermanentStatus('URL renamed.', 'success');
            } catch (error) {
                setPermanentStatus(error instanceof Error ? error.message : 'The URL could not be changed.', 'error');
            } finally {
                if (button) button.disabled = false;
            }
        });

        searchInput.addEventListener('input', applyFilters);
        typeFilter.addEventListener('change', applyFilters);
        selectVisible.addEventListener('change', () => {
            rows().filter((row) => !row.hidden).forEach((row) => {
                const checkbox = row.querySelector('.row-select');
                if (checkbox) checkbox.checked = selectVisible.checked;
            });
            updateSelection();
        });
        document.addEventListener('change', (event) => {
            if (event.target instanceof HTMLInputElement && event.target.matches('.row-select')) updateSelection();
        });
        document.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target) return;
            const previewLink = target.closest('[data-preview-link]');
            if (previewLink) {
                event.preventDefault();
                const filename = previewLink.dataset.filename;
                const row = rows().find((candidate) => candidate.dataset.filename === filename);
                if (previewPanel.dataset.previewName === filename && !previewPanel.hidden) {
                    closePreview();
                } else if (row) {
                    showPreview(filename, row.dataset.originalName || '');
                }
                return;
            }
            if (target.closest('#close-preview')) {
                event.preventDefault();
                closePreview();
            }
        });
        document.addEventListener('submit', (event) => {
            const target = event.target instanceof HTMLFormElement ? event.target : null;
            if (!target || !target.matches('.delete-form')) return;
            event.preventDefault();
            openDeleteDialog([target.querySelector('[name=filename]').value]);
        });
        deleteSelected.addEventListener('click', () => openDeleteDialog(selectedBoxes().map((box) => box.value)));
        cancelDelete.addEventListener('click', () => dialog.close());
        dialog.addEventListener('cancel', (event) => {
            if (busy) event.preventDefault();
        });
        confirmDelete.addEventListener('click', deletePending);

        applyFilters();
        updateStats();
        updatePermanentStats();
    })();
    </script>
</body>
</html>
