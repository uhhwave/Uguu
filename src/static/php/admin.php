<?php

/*
 * Private Uguu admin dashboard.
 * Access is disabled unless UGUU_ADMIN_PASSWORD is supplied by a Kubernetes
 * Secret. Upload metadata (original name, size, MIME) is available only for
 * uploads made after this dashboard was installed. Uploader IPs are not
 * recorded.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\ChunkUpload;
use Pomf\Uguu\Classes\ClientIp;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\SecurityHeaders;

$scriptNonce = SecurityHeaders::nonce();
header('Content-Type: text/html; charset=utf-8');
SecurityHeaders::apply('nonce', $scriptNonce);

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
    return ClientIp::trusted();
}

function uguuAdminLoginKey(): string
{
    return 'uguu-admin-login-' . hash('sha256', uguuAdminClientIp());
}

/** Only failed attempts count toward the lockout. */
function uguuAdminLoginAllowed(): bool
{
    if (function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled()) {
        $count = apcu_fetch(uguuAdminLoginKey(), $found);
        return !$found || (int) $count < 10;
    }
    $attempts = $_SESSION['uguu_admin_login_attempts'] ?? ['start' => 0, 'count' => 0];
    return (time() - (int) ($attempts['start'] ?? 0)) > 900 ||
        (int) ($attempts['count'] ?? 0) < 10;
}

function uguuAdminLoginFailed(): void
{
    if (function_exists('apcu_add') && function_exists('apcu_enabled') && apcu_enabled()) {
        $key = uguuAdminLoginKey();
        if (!apcu_add($key, 1, 900)) {
            apcu_inc($key, 1, $ok, 900);
        }
        return;
    }
    $now = time();
    $attempts = $_SESSION['uguu_admin_login_attempts'] ?? ['start' => $now, 'count' => 0];
    if (($now - (int) ($attempts['start'] ?? 0)) > 900) {
        $attempts = ['start' => $now, 'count' => 0];
    }
    $attempts['count'] = (int) ($attempts['count'] ?? 0) + 1;
    $_SESSION['uguu_admin_login_attempts'] = $attempts;
}

function uguuAdminLoginReset(): void
{
    if (function_exists('apcu_delete') && function_exists('apcu_enabled') && apcu_enabled()) {
        apcu_delete(uguuAdminLoginKey());
    }
    unset($_SESSION['uguu_admin_login_attempts']);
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
    return Config::expireSeconds($config);
}

const UGUU_ADMIN_PAGE_SIZE = 100;

/** Whitelist of settings editable from the admin panel. */
function uguuAdminSettingsSchema(): array
{
    return [
        'siteName' => ['label' => 'Site name', 'type' => 'string', 'max' => 120, 'env' => 'UGUU_SITE_NAME'],
        'subTitle' => ['label' => 'Subtitle', 'type' => 'string', 'max' => 200, 'env' => null],
        'DOMAIN' => ['label' => 'Primary domain', 'type' => 'string', 'max' => 255, 'env' => 'UGUU_DOMAIN'],
        'FILE_DOMAIN' => ['label' => 'File domain', 'type' => 'string', 'max' => 255, 'env' => 'UGUU_FILE_DOMAIN'],
        'abuseContact' => ['label' => 'Abuse contact', 'type' => 'string', 'max' => 255, 'env' => 'UGUU_ABUSE_CONTACT'],
        'infoContact' => ['label' => 'Info contact', 'type' => 'string', 'max' => 255, 'env' => 'UGUU_INFO_CONTACT'],
        'expireTime' => ['label' => 'Default expiry amount', 'type' => 'int', 'min' => 1, 'max' => 365, 'env' => 'UGUU_EXPIRE_TIME'],
        'expireTimeUnit' => ['label' => 'Default expiry unit', 'type' => 'enum', 'options' => ['hours', 'days', 'weeks'], 'env' => 'UGUU_EXPIRE_TIME_UNIT'],
        'max_upload_size' => ['label' => 'Max upload size (MiB)', 'type' => 'int', 'min' => 1, 'max' => 2000, 'env' => 'UGUU_MAX_UPLOAD_SIZE'],
        'RATE_LIMIT_FILES' => ['label' => 'Rate limit (files per window)', 'type' => 'int', 'min' => 1, 'max' => 1000, 'env' => 'UGUU_RATE_LIMIT_FILES'],
        'RATE_LIMIT_TIMEOUT' => ['label' => 'Rate limit window (seconds)', 'type' => 'int', 'min' => 1, 'max' => 86400, 'env' => 'UGUU_RATE_LIMIT_TIMEOUT'],
        'RATE_LIMIT_BYTES_MB' => ['label' => 'Rate limit (MiB per window, blank = unlimited)', 'type' => 'int', 'min' => 1, 'max' => 100000, 'env' => 'UGUU_RATE_LIMIT_BYTES_MB', 'optional' => true],
        'donationBanner' => ['label' => 'Show donation banner', 'type' => 'bool', 'env' => null],
        'malwareBanner' => ['label' => 'Show malware warning banner', 'type' => 'bool', 'env' => null],
        'showGithub' => ['label' => 'Show GitHub link', 'type' => 'bool', 'env' => null],
        'paypalUrl' => ['label' => 'PayPal URL', 'type' => 'string', 'max' => 500, 'env' => null],
        'kofiUrl' => ['label' => 'Ko-fi URL', 'type' => 'string', 'max' => 500, 'env' => null],
        'bitcoinAddress' => ['label' => 'Bitcoin address', 'type' => 'string', 'max' => 255, 'env' => null],
        'ethereumAddress' => ['label' => 'Ethereum address', 'type' => 'string', 'max' => 255, 'env' => null],
        'SiteMetaInfo' => ['label' => 'Site meta description', 'type' => 'string', 'max' => 1000, 'env' => null],
    ];
}

/** Matches Config::applyEnv(): only non-empty UGUU_* values override config.json. */
function uguuAdminEnvOverrides(array $schema): array
{
    $overrides = [];
    foreach ($schema as $key => $spec) {
        $env = $spec['env'] ?? null;
        if ($env === null) {
            continue;
        }
        $value = getenv($env);
        if ($value !== false && $value !== '') {
            $overrides[$key] = $env;
        }
    }
    return $overrides;
}

function uguuAdminSettingValue(array $values, string $key): string
{
    $value = $values[$key] ?? '';
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    return is_string($value) ? $value : '';
}

function uguuAdminValidateSetting(string $key, array $spec, mixed $raw): mixed
{
    $label = $spec['label'] ?? $key;
    if (is_array($raw) || is_object($raw)) {
        throw new InvalidArgumentException($label . ' must be a single value.');
    }
    if (($spec['type'] ?? '') === 'bool') {
        if ($raw === true || $raw === 1 || $raw === '1') {
            return true;
        }
        if ($raw === false || $raw === 0 || $raw === '0') {
            return false;
        }
        throw new InvalidArgumentException($label . ' must be a boolean.');
    }
    if (($spec['optional'] ?? false) && ($raw === null || $raw === '')) {
        return null;
    }
    if (($spec['type'] ?? '') === 'int') {
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $value = (int) trim($raw);
        } else {
            throw new InvalidArgumentException($label . ' must be a whole number.');
        }
        if ($value < ($spec['min'] ?? 1) || $value > ($spec['max'] ?? PHP_INT_MAX)) {
            throw new InvalidArgumentException($label . ' must be between ' . $spec['min'] . ' and ' . $spec['max'] . '.');
        }
        return $value;
    }
    if (!is_string($raw)) {
        throw new InvalidArgumentException($label . ' must be text.');
    }
    $value = trim($raw);
    if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
        throw new InvalidArgumentException($label . ' contains invalid control characters.');
    }
    if (mb_strlen($value, 'UTF-8') > ($spec['max'] ?? 1000)) {
        throw new InvalidArgumentException($label . ' is too long (maximum ' . $spec['max'] . ' characters).');
    }
    if (($spec['type'] ?? '') === 'enum') {
        if (!in_array($value, $spec['options'] ?? [], true)) {
            throw new InvalidArgumentException($label . ' must be one of: ' . implode(', ', $spec['options'] ?? []) . '.');
        }
    }
    return $value;
}

/** Validate the whitelist and atomically replace config.json, preserving other keys. */
function uguuAdminSaveSettings(): void
{
    $schema = uguuAdminSettingsSchema();
    $overrides = uguuAdminEnvOverrides($schema);
    $submitted = $_POST['settings'] ?? null;
    if ($submitted === null) {
        $submitted = $_POST;
        unset($submitted['action'], $submitted['csrf']);
    }
    if (!is_array($submitted)) {
        throw new InvalidArgumentException('The settings payload is invalid.');
    }
    foreach (array_keys($submitted) as $key) {
        if (!array_key_exists($key, $schema)) {
            throw new InvalidArgumentException('Unknown setting: ' . (string) $key . '.');
        }
        if (isset($overrides[$key])) {
            unset($submitted[$key]);
        }
    }

    $diff = [];
    foreach ($submitted as $key => $raw) {
        $diff[$key] = uguuAdminValidateSetting((string) $key, $schema[$key], $raw);
    }

    $path = Config::path();
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('config.json could not be read. Check that the file exists.');
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('config.json could not be read. Check file permissions.');
    }
    try {
        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('config.json contains invalid JSON; settings were not changed.');
    }
    if (!$decoded instanceof stdClass) {
        throw new RuntimeException('config.json must contain a JSON object; settings were not changed.');
    }
    $dir = dirname($path);
    if (!is_writable($path) || !is_writable($dir)) {
        throw new RuntimeException('config.json is not writable. Check permissions on config.json and its directory.');
    }

    foreach ($diff as $key => $value) {
        if ($value === null) {
            unset($decoded->{$key});
        } else {
            $decoded->{$key} = $value;
        }
    }
    try {
        $json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('The updated settings could not be encoded.');
    }
    $tmp = @tempnam($dir, '.uguu-config-');
    if ($tmp === false) {
        throw new RuntimeException('config.json is not writable: a temporary file could not be created in its directory.');
    }
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('config.json is not writable: the temporary settings file could not be written.');
    }
    $mode = @fileperms($path);
    if ($mode !== false) {
        @chmod($tmp, $mode & 0777);
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('config.json is not writable: the settings file could not be replaced.');
    }
    Config::reload();
}

function uguuAdminFilesSql(string $expr, int $now, int $pageSize, int $offset): array
{
    $where = $expr . ' > ' . $now;
    return [
        'SELECT COUNT(*) AS total, COALESCE(SUM(f.size), 0) AS bytes, MIN(' . $expr .
            ') AS oldest_expiry FROM files f WHERE ' . $where,
        'SELECT f.filename, f.date, ' . $expr . ' AS expires_at FROM files f WHERE ' . $where .
            ' ORDER BY f.date DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset,
    ];
}

function uguuAdminPageUrl(array $params, int $page): string
{
    $params['page'] = $page;
    return '/admin.php?' . http_build_query($params);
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

function uguuAdminLoadData(int $requestedPage = 1, int $pageSize = UGUU_ADMIN_PAGE_SIZE): array
{
    $config = Config::load();
    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/');
    $database = new Database($config);
    $pdo = $database->DB;
    $expirySeconds = uguuAdminExpirySeconds($config);
    $now = time();

    // Migration v3 adds files.expires_at (absolute unix timestamp). Detect it
    // so dashboards on older schemas keep working without the column.
    $hasExpiresColumn = true;
    if ($database->dbType === 'sqlite') {
        try {
            $columns = $pdo->query('PRAGMA table_info(files)')->fetchAll(PDO::FETCH_ASSOC);
            $names = array_map(static fn (array $column): string => strtolower((string) ($column['name'] ?? '')), $columns);
            $hasExpiresColumn = in_array('expires_at', $names, true);
        } catch (PDOException) {
            // The queries below decide whether the column is usable.
        }
    }
    $coalesce = 'COALESCE(f.expires_at, f.date + ' . $expirySeconds . ')';
    $simple = 'f.date + ' . $expirySeconds;
    $expr = $hasExpiresColumn ? $coalesce : $simple;

    [$statsSql] = uguuAdminFilesSql($expr, $now, $pageSize, 0);
    try {
        $stats = $pdo->query($statsSql)->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if (!$hasExpiresColumn) {
            throw $e;
        }
        $hasExpiresColumn = false;
        $expr = $simple;
        [$statsSql] = uguuAdminFilesSql($expr, $now, $pageSize, 0);
        $stats = $pdo->query($statsSql)->fetch(PDO::FETCH_ASSOC);
    }
    $stats = is_array($stats) ? $stats : [];
    $totalRows = max(0, (int) ($stats['total'] ?? 0));
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $page = min(max(1, $requestedPage), $totalPages);
    $offset = ($page - 1) * $pageSize;

    [, $rowsSql] = uguuAdminFilesSql($expr, $now, $pageSize, $offset);
    $rows = $pdo->query($rowsSql)->fetchAll(PDO::FETCH_ASSOC);

    $filenames = [];
    foreach ($rows as $row) {
        $filename = (string) ($row['filename'] ?? '');
        if (uguuAdminValidFilename($filename)) {
            $filenames[] = $filename;
        }
    }
    $metadata = [];
    if ($filenames !== []) {
        try {
            $placeholders = implode(', ', array_fill(0, count($filenames), '?'));
            $stmt = $pdo->prepare('SELECT * FROM uguu_admin_uploads WHERE filename IN (' . $placeholders . ')');
            $stmt->execute($filenames);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $metadata[(string) $row['filename']] = $row;
            }
        } catch (Throwable $e) {
            // The table appears with the first upload after this dashboard is installed.
        }
    }

    $files = [];
    $metadataAvailable = false;
    $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
    foreach ($rows as $row) {
        $filename = (string) ($row['filename'] ?? '');
        if (!uguuAdminValidFilename($filename)) {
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
        if (($meta['original_name'] ?? '') !== '' || ($meta['client_mime'] ?? '') !== '') {
            $metadataAvailable = true;
        }
        $uploadedAt = uguuAdminTimestamp($meta['uploaded_at'] ?? $row['date'] ?? null);
        if ($uploadedAt === null) {
            $mtime = @filemtime($path);
            $uploadedAt = $mtime !== false ? $mtime : $now;
        }
        $storedExpiry = $hasExpiresColumn ? uguuAdminTimestamp($row['expires_at'] ?? null) : null;
        $expiresAt = $storedExpiry ?? ($uploadedAt + $expirySeconds);
        if ($expiresAt <= $now) {
            continue;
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
            'url' => uguuAdminFileUrl($config, $filename),
            'extension' => pathinfo($filename, PATHINFO_EXTENSION),
            'client_mime' => (string) ($meta['client_mime'] ?? ''),
            'detected_mime' => is_string($detectedMime) ? $detectedMime : '',
            'previewable' => is_string($detectedMime) && uguuAdminIsTextMime($detectedMime),
            'category' => is_string($detectedMime) ? uguuAdminFileCategory($detectedMime) : 'other',
            'modified' => $modifiedAt !== false ? $modifiedAt : null,
        ];
    }

    usort($files, static fn (array $a, array $b): int => $b['uploaded'] <=> $a['uploaded']);

    return [
        'files' => $files,
        'total_bytes' => max(0, (int) ($stats['bytes'] ?? 0)),
        'oldest_expiry' => uguuAdminTimestamp($stats['oldest_expiry'] ?? null),
        'metadata_available' => $metadataAvailable,
        'total_rows' => $totalRows,
        'total_pages' => $totalPages,
        'page' => $page,
        'page_size' => $pageSize,
        'range_start' => $totalRows === 0 ? 0 : $offset + 1,
        'range_end' => min($offset + $pageSize, $totalRows),
        'expires_column' => $hasExpiresColumn,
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

    $config = Config::load();
    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/');
    if ($filesRoot === '') {
        throw new RuntimeException('The Uguu storage directory is not configured.');
    }

    $db = (new Database($config))->DB;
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
    SecurityHeaders::apply('api');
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
    return Config::load();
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
    return (new Database(uguuAdminConfig()))->DB;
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
    if ($free !== false && $free < ($size + 64 * 1024 * 1024)) {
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
            $config = Config::load();
            $pdo = (new Database($config))->DB;
            $stmt = $pdo->prepare('SELECT date FROM files WHERE filename = :f LIMIT 1');
            $stmt->execute([':f' => $filename]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                uguuAdminJsonResponse(['success' => false, 'error' => 'That file is no longer available.'], 404);
            }
            $path = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/' . $filename;
            if (!is_file($path)) {
                uguuAdminJsonResponse(['success' => false, 'error' => 'That file is no longer available.'], 404);
            }
            $expiry = uguuAdminTimestamp($row['date'] ?? null);
            if ($expiry !== null && $expiry + uguuAdminExpirySeconds($config) <= time()) {
                uguuAdminJsonResponse(['success' => false, 'error' => 'That file is no longer available.'], 404);
            }
            $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
            $detected = $finfo !== null ? @$finfo->file($path) : false;
            $mime = is_string($detected) ? $detected : '';
            if (!uguuAdminIsTextMime($mime)) {
                uguuAdminJsonResponse(['success' => false, 'error' => 'Preview is available for text files only.'], 415);
            }
            $preview = uguuAdminReadPreview(['path' => $path, 'size' => @filesize($path)]);
        } catch (RuntimeException $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            uguuAdminJsonResponse(['success' => false, 'error' => 'The preview could not be loaded.'], 500);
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
            uguuAdminLoginReset();
            session_regenerate_id(true);
            $_SESSION['uguu_admin_authenticated'] = true;
            $_SESSION['uguu_admin_csrf'] = bin2hex(random_bytes(32));
            header('Location: /admin.php', true, 303);
            exit;
        } else {
            uguuAdminLoginFailed();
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
    } elseif ($action === 'save_settings') {
        if (($_SESSION['uguu_admin_authenticated'] ?? false) !== true) {
            http_response_code(403);
            $error = 'Sign in before changing settings.';
        } else {
            try {
                uguuAdminSaveSettings();
                $_SESSION['uguu_admin_notice'] = 'Settings saved.';
                header('Location: /admin.php?tab=settings#settings', true, 303);
                exit;
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                $error = $e->getMessage();
            } catch (RuntimeException $e) {
                http_response_code(500);
                $error = $e->getMessage();
            }
        }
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
$requestedPage = 1;
$pageParam = $_GET['page'] ?? '';
if (is_string($pageParam) && preg_match('/^\d+$/', trim($pageParam)) === 1) {
    $requestedPage = max(1, (int) trim($pageParam));
}
$queryParams = [];
foreach ($_GET as $key => $value) {
    if (in_array($key, ['page', 'ajax'], true)) {
        continue;
    }
    if (is_string($value) || is_int($value)) {
        $queryParams[(string) $key] = $value;
    }
}
$activeTab = ($_GET['tab'] ?? '') === 'settings' ? 'settings' : 'dashboard';
$settingsSchema = uguuAdminSettingsSchema();
$envOverrides = uguuAdminEnvOverrides($settingsSchema);
$settingsValues = [];
try {
    $settingsValues = Config::load();
} catch (Throwable $e) {
    $error = $error !== '' ? $error : 'The current settings could not be read.';
}
if ($error !== '' && $action === 'save_settings' && isset($_POST['settings']) && is_array($_POST['settings'])) {
    foreach ($_POST['settings'] as $key => $value) {
        if (array_key_exists($key, $settingsSchema) && (is_string($value) || is_int($value))) {
            $settingsValues[$key] = $value;
        }
    }
}
$settingsGroupStarts = [
    'siteName' => 'Site identity',
    'expireTime' => 'Uploads & expiry',
    'RATE_LIMIT_FILES' => 'Rate limits',
    'donationBanner' => 'Banners & links',
];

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
        <style nonce="<?= uguuAdminEscape($scriptNonce) ?>">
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

if (random_int(1, 100) === 1) {
    try {
        (new ChunkUpload(Config::load(), ClientIp::trusted()))->gc();
    } catch (Throwable) {
        // GC is best-effort; the scheduled worker also performs it.
    }
}
try {
    $data = uguuAdminLoadData($requestedPage);
} catch (Throwable $e) {
    http_response_code(500);
    $error = 'The dashboard could not read Uguu’s local database.';
    $data = [
        'files' => [], 'total_bytes' => 0, 'oldest_expiry' => null, 'metadata_available' => false,
        'total_rows' => 0, 'total_pages' => 1, 'page' => 1, 'page_size' => UGUU_ADMIN_PAGE_SIZE,
        'range_start' => 0, 'range_end' => 0, 'expires_column' => false,
    ];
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
try {
    $pdo = (new Database(Config::load()))->DB;
    foreach ($pdo->query('SELECT filename FROM files')->fetchAll(PDO::FETCH_COLUMN) as $filename) {
        $extension = strtolower((string) pathinfo((string) $filename, PATHINFO_EXTENSION));
        if ($extension !== '') {
            $fileExtensions[$extension] = true;
        }
    }
} catch (Throwable $e) {
    foreach ($data['files'] as $file) {
        $extension = strtolower((string) $file['extension']);
        if ($extension !== '') {
            $fileExtensions[$extension] = true;
        }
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
    <style nonce="<?= uguuAdminEscape($scriptNonce) ?>">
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
        .tabs{display:flex;gap:8px;margin:0 0 18px;padding-bottom:10px;border-bottom:1px solid var(--border)}
        .tabs a{padding:7px 14px;border:1px solid var(--border);border-radius:7px;background:var(--surface);color:var(--muted);text-decoration:none;font-size:13px;font-weight:600}
        .tabs a:hover{border-color:var(--pink);color:var(--pink-dark)}
        .tabs a[aria-current=page]{border-color:var(--pink);background:var(--soft);color:var(--pink-dark)}
        .pagination{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin:0 0 12px;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--surface)}
        .page-summary,.page-indicator{color:var(--muted);font-size:12px}
        .page-links{display:flex;align-items:center;gap:10px}
        .page-links a{padding:6px 11px;border:1px solid var(--border);border-radius:6px;background:var(--raised);color:var(--text);text-decoration:none;font-size:13px;font-weight:600}
        .page-links a:hover{border-color:var(--pink);color:var(--pink-dark)}
        .page-disabled{padding:6px 11px;border:1px solid var(--border);border-radius:6px;color:var(--muted);opacity:.5;font-size:13px}
        .settings-intro{margin:0 0 16px;color:var(--muted);font-size:12px}
        .settings-group{margin:18px 0 12px;padding-bottom:6px;border-bottom:1px solid var(--border);font-size:14px}
        .settings-group:first-of-type{margin-top:0}
        .settings-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px}
        .settings-field{display:grid;gap:5px;align-content:start}
        .settings-field label{color:var(--muted);font-size:12px;font-weight:600}
        .settings-field input[type=text],.settings-field input[type=number],.settings-field select{width:100%;padding:9px 10px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);font:inherit}
        .settings-field input[readonly],.settings-field select:disabled{opacity:.65;cursor:not-allowed}
        .settings-flag{display:flex!important;align-items:center;gap:8px;padding:10px 0;cursor:pointer}
        .settings-flag input{width:16px;height:16px;accent-color:var(--pink)}
        .settings-flag input:disabled{cursor:not-allowed}
        .env-note{color:var(--pink-dark);font-size:11px}
        .settings-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin-top:18px;padding-top:14px;border-top:1px solid var(--border)}
        .settings-actions button{padding:9px 16px;border-color:var(--pink);background:var(--pink);color:#1b1d22;font-weight:650}
        .settings-actions button:hover{background:var(--pink-dark);color:#1b1d22}
        @media(max-width:760px){.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.card{padding:12px}.value{font-size:18px}.settings-grid{grid-template-columns:1fr}}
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
    <nav class="tabs" aria-label="Admin sections">
        <a href="/admin.php" <?= $activeTab === 'dashboard' ? 'aria-current="page"' : '' ?>>Dashboard</a>
        <a href="/admin.php?tab=settings#settings" <?= $activeTab === 'settings' ? 'aria-current="page"' : '' ?>>Settings</a>
    </nav>
    <div id="dashboard-view" <?= $activeTab === 'settings' ? 'hidden' : '' ?>>
    <?php if (!$data['metadata_available']): ?>
        <div class="notice">Upload metadata is available only for uploads made after this dashboard was installed. Older uploads may show unavailable original names and client MIME types. Recorded metadata is removed when its file is deleted or expires.</div>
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
    <section class="stats" id="stats" aria-label="Upload statistics" data-total-files="<?= (int) $data['total_rows'] ?>" data-total-bytes="<?= (int) $data['total_bytes'] ?>" data-oldest-expiry="<?= $data['oldest_expiry'] !== null ? (int) $data['oldest_expiry'] : '' ?>">
        <div class="card"><div class="label">Files stored</div><div class="value" id="files-count"><?= number_format($data['total_rows']) ?></div></div>
        <div class="card"><div class="label">Storage used</div><div class="value" id="storage-used" data-bytes="<?= (int) $data['total_bytes'] ?>"><?= uguuAdminEscape(uguuAdminFormatBytes($data['total_bytes'])) ?></div></div>
        <div class="card"><div class="label">Oldest expiry</div><div class="value" id="oldest-expiry" data-expiry="<?= $data['oldest_expiry'] !== null ? (int) $data['oldest_expiry'] : '' ?>" style="font-size:15px"><?= uguuAdminEscape(uguuAdminDate($data['oldest_expiry'])) ?></div></div>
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
        <nav class="pagination" aria-label="Upload pages">
            <span class="page-summary">Showing <?= number_format($data['range_start']) ?>–<?= number_format($data['range_end']) ?> of <?= number_format($data['total_rows']) ?></span>
            <div class="page-links">
                <?php if ($data['page'] > 1): ?>
                    <a href="<?= uguuAdminEscape(uguuAdminPageUrl($queryParams, $data['page'] - 1)) ?>" rel="prev">Previous</a>
                <?php else: ?>
                    <span class="page-disabled" aria-disabled="true">Previous</span>
                <?php endif; ?>
                <span class="page-indicator">Page <?= number_format($data['page']) ?> of <?= number_format($data['total_pages']) ?></span>
                <?php if ($data['page'] < $data['total_pages']): ?>
                    <a href="<?= uguuAdminEscape(uguuAdminPageUrl($queryParams, $data['page'] + 1)) ?>" rel="next">Next</a>
                <?php else: ?>
                    <span class="page-disabled" aria-disabled="true">Next</span>
                <?php endif; ?>
            </div>
        </nav>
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
            <thead><tr><th>Select</th><th>Original filename</th><th>Stored filename</th><th>Public URL</th><th>Extension</th><th>Size</th><th>Uploaded</th><th>File modified</th><th>Expires</th><th>Reported MIME</th><th>Detected MIME</th><th>Actions</th></tr></thead>
            <tbody><?php foreach ($data['files'] as $file): ?>
                <tr data-file-row data-filename="<?= uguuAdminEscape($file['name']) ?>" data-original-name="<?= uguuAdminEscape($file['original_name']) ?>" data-file-type="<?= uguuAdminEscape($file['category']) ?>" data-file-extension="<?= uguuAdminEscape(strtolower((string) $file['extension'])) ?>" data-size="<?= (int) $file['size'] ?>" data-uploaded="<?= (int) $file['uploaded'] ?>" data-expires="<?= (int) $file['expires'] ?>" data-search="<?= uguuAdminEscape($file['original_name'] . ' ' . $file['name'] . ' ' . $file['detected_mime'] . ' ' . $file['client_mime']) ?>">
                    <td><input class="row-select" type="checkbox" value="<?= uguuAdminEscape($file['name']) ?>" aria-label="Select <?= uguuAdminEscape($file['name']) ?>"></td>
                    <td title="<?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : 'Not recorded for this upload') ?>"><?= uguuAdminEscape($file['original_name'] !== '' ? $file['original_name'] : 'Not recorded') ?></td>
                    <td title="<?= uguuAdminEscape($file['name']) ?>"><?= uguuAdminEscape($file['name']) ?></td>
                    <td class="file-url"><?php if ($file['url'] !== null): ?><a href="<?= uguuAdminEscape($file['url']) ?>" target="_blank" rel="noopener noreferrer"><?= uguuAdminEscape($file['url']) ?></a><?php else: ?>Unavailable<?php endif; ?></td>
                    <td><?= uguuAdminEscape($file['extension'] !== '' ? $file['extension'] : 'None') ?></td>
                    <td><?= uguuAdminEscape(uguuAdminFormatBytes($file['size'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['uploaded'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['modified'])) ?></td>
                    <td><?= uguuAdminEscape(uguuAdminDate($file['expires'])) ?></td>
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
    </div>
    <?php if ($activeTab === 'settings'): ?>
    <section class="panel" id="settings" aria-labelledby="settings-title">
        <h2 id="settings-title">Settings</h2>
        <p class="settings-intro">Changes are written atomically to <code>config.json</code> and take effect immediately. Values marked “environment override” are controlled by <code>UGUU_*</code> variables and are left untouched.</p>
        <form method="post" action="/admin.php?tab=settings#settings">
            <input type="hidden" name="action" value="save_settings">
            <input type="hidden" name="csrf" value="<?= uguuAdminEscape($csrf) ?>">
            <?php $inGroup = false; ?>
            <?php foreach ($settingsSchema as $key => $spec): ?>
                <?php if (isset($settingsGroupStarts[$key])): ?>
                    <?php if ($inGroup): ?></div><?php endif; ?>
                    <h3 class="settings-group"><?= uguuAdminEscape($settingsGroupStarts[$key]) ?></h3>
                    <div class="settings-grid">
                    <?php $inGroup = true; ?>
                <?php endif; ?>
                <?php
                $fieldId = 'setting-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $key);
                $fieldName = 'settings[' . $key . ']';
                $fieldValue = uguuAdminSettingValue($settingsValues, $key);
                $fieldEnv = $envOverrides[$key] ?? null;
                $fieldType = $spec['type'];
                ?>
                <div class="settings-field">
                    <?php if ($fieldType === 'bool'): ?>
                        <label class="settings-flag" for="<?= uguuAdminEscape($fieldId) ?>">
                            <?php if ($fieldEnv === null): ?><input type="hidden" name="<?= uguuAdminEscape($fieldName) ?>" value="0"><?php endif; ?>
                            <input id="<?= uguuAdminEscape($fieldId) ?>" type="checkbox" name="<?= uguuAdminEscape($fieldName) ?>" value="1" <?= $fieldValue === '1' ? 'checked' : '' ?> <?= $fieldEnv !== null ? 'disabled' : '' ?>>
                            <span><?= uguuAdminEscape($spec['label']) ?></span>
                        </label>
                    <?php else: ?>
                        <label for="<?= uguuAdminEscape($fieldId) ?>"><?= uguuAdminEscape($spec['label']) ?></label>
                        <?php if ($fieldType === 'enum'): ?>
                            <select id="<?= uguuAdminEscape($fieldId) ?>" name="<?= uguuAdminEscape($fieldName) ?>" <?= $fieldEnv !== null ? 'disabled' : '' ?>>
                                <?php foreach ($spec['options'] as $option): ?>
                                    <option value="<?= uguuAdminEscape($option) ?>" <?= $fieldValue === $option ? 'selected' : '' ?>><?= uguuAdminEscape($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input id="<?= uguuAdminEscape($fieldId) ?>" type="<?= $fieldType === 'int' ? 'number' : 'text' ?>" name="<?= uguuAdminEscape($fieldName) ?>" value="<?= uguuAdminEscape($fieldValue) ?>"
                                <?php if ($fieldType === 'int'): ?>min="<?= (int) $spec['min'] ?>" max="<?= (int) $spec['max'] ?>" step="1"<?php else: ?>maxlength="<?= (int) $spec['max'] ?>"<?php endif; ?>
                                <?= $fieldEnv !== null ? 'readonly' : '' ?>>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($fieldEnv !== null): ?>
                        <span class="env-note">Environment override (<?= uguuAdminEscape($fieldEnv) ?>) — read-only</span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($inGroup): ?></div><?php endif; ?>
            <div class="settings-actions">
                <button type="submit">Save settings</button>
                <span class="note">Unknown keys and out-of-range values are rejected.</span>
            </div>
        </form>
    </section>
    <?php endif; ?>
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
            filterSummary.textContent = `Showing ${visible} of ${allRows.length} uploads on this page · selections stay when filters change`;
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

        const statsEl = document.getElementById('stats');
        let totalFiles = Number(statsEl.dataset.totalFiles || 0);
        let totalBytes = Number(statsEl.dataset.totalBytes || 0);
        let oldestExpiry = Number(statsEl.dataset.oldestExpiry || 0) || null;

        const updateStats = () => {
            document.getElementById('files-count').textContent = totalFiles.toLocaleString();
            document.getElementById('active-upload-count').textContent = totalFiles.toLocaleString();
            document.getElementById('storage-used').textContent = formatBytes(totalBytes);
            document.getElementById('storage-used').dataset.bytes = String(totalBytes);
            document.getElementById('oldest-expiry').textContent = formatUtc(oldestExpiry);
            document.getElementById('oldest-expiry').dataset.expiry = oldestExpiry === null ? '' : String(oldestExpiry);
            statsEl.dataset.totalFiles = String(totalFiles);
            statsEl.dataset.totalBytes = String(totalBytes);
            statsEl.dataset.oldestExpiry = oldestExpiry === null ? '' : String(oldestExpiry);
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
            const removedExpires = [];
            filenames.forEach((filename) => {
                const row = rows().find((candidate) => candidate.dataset.filename === filename);
                if (row) {
                    totalFiles = Math.max(0, totalFiles - 1);
                    totalBytes = Math.max(0, totalBytes - Number(row.dataset.size || 0));
                    removedExpires.push(Number(row.dataset.expires || 0));
                    row.remove();
                }
                if (previewPanel.dataset.previewName === filename) closePreview();
            });
            if (oldestExpiry !== null && removedExpires.includes(oldestExpiry)) {
                const remaining = rows()
                    .map((row) => Number(row.dataset.expires || 0))
                    .filter((value) => value > 0);
                oldestExpiry = remaining.length ? Math.min(...remaining) : (totalFiles > 0 ? oldestExpiry : null);
            }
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
