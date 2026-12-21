<?php

/*
 * Uguu
 *
 * @copyright Copyright (c) 2022-2025 Go Johansson (nokonoko) <neku@pomf.se> <github.com/nokonoko>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * wavee.ovh patch: delete links.
 *
 * Every upload is answered with a secret delete token (see upload.php). This
 * endpoint removes the file that token was issued for:
 *
 *   GET  delete.php?token=<token>   -> a confirmation page (nothing is deleted)
 *   POST delete.php  token=<token>   -> deletes the file, answers with JSON
 *
 * Only the SHA-256 of the token is stored, the token itself is 256 bits of
 * randomness, and attempts are rate limited per IP.
 */

require_once __DIR__ . '/../vendor/autoload.php';

function deleteConfig(): array
{
    $raw = @file_get_contents(__DIR__ . '/../config.json');
    $config = json_decode((string) $raw, true);
    return is_array($config) ? $config : [];
}

function deleteDb(array $config): ?PDO
{
    $path = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    if ($path === '' || !is_file($path)) {
        return null;
    }
    try {
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $db->exec(
            // fuck it we ball ion need an orm for this shit hahahaah
            'CREATE TABLE IF NOT EXISTS uguu_deletes (' .
            'token TEXT PRIMARY KEY, filename TEXT NOT NULL, created INTEGER NOT NULL)'
        );
    } catch (Throwable $e) {
        error_clear_last();
        return null;
    }
    return $db;
}

function deleteJson(int $status, array $payload): void
{
    error_clear_last();
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function deleteClientIp(): string
{
    $candidates = [
        $_SERVER['REMOTE_ADDR'] ?? '',
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_REAL_IP'] ?? '',
    ];
    foreach ($candidates as $candidate) {
        $ip = filter_var(
            (string) $candidate,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 | FILTER_NULL_ON_FAILURE
        );
        if ($ip !== false) {
            return (string) $ip;
        }
    }
    return 'unknown';
}

/**
 * Limits delete attempts to 30 per minute per IP. A stolen token is useless
 * without this, and it keeps a guessing loop from hammering the database.
 */
function deleteRateLimited(): bool
{
    if (!function_exists('apcu_fetch')) {
        return false;
    }
    $key = 'uguu-delete-' . hash('xxh3', deleteClientIp());
    $count = apcu_fetch($key);
    if ($count === false) {
        $count = 0;
    }
    if ($count >= 30) {
        return true;
    }
    apcu_store($key, $count + 1, 60);
    return false;
}

function deleteCheckRecent(array $config): void
{
    $rawTokens = $_POST['tokens'] ?? null;
    if (!is_array($rawTokens) || count($rawTokens) > 8) {
        deleteJson(400, ['success' => false, 'description' => 'Invalid recent upload check.']);
    }

    $tokens = array_values($rawTokens);
    foreach ($tokens as $token) {
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            deleteJson(400, ['success' => false, 'description' => 'Invalid recent upload check.']);
        }
    }
    if ($tokens === []) {
        deleteJson(200, ['success' => true, 'active' => []]);
    }
    if (deleteRateLimited()) {
        deleteJson(429, ['success' => false, 'description' => 'Too many delete attempts, please wait a minute.']);
    }

    $db = deleteDb($config);
    if ($db === null) {
        deleteJson(500, ['success' => false, 'description' => 'Cannot reach the database.']);
    }

    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
    $active = [];
    try {
        $stmt = $db->prepare(
            'SELECT f.filename FROM uguu_deletes d ' .
            'INNER JOIN files f ON f.filename = d.filename WHERE d.token = :t'
        );
        foreach ($tokens as $index => $token) {
            $stmt->execute([':t' => hash('sha256', $token)]);
            $filename = $stmt->fetchColumn();
            if (
                !is_string($filename) || $filename === '' || $filename[0] === '.' ||
                basename($filename) !== $filename || str_contains($filename, '/') ||
                str_contains($filename, '\\') || str_contains($filename, '..')
            ) {
                continue;
            }
            $path = $filesRoot . $filename;
            clearstatcache(true, $path);
            if (is_file($path)) {
                $active[] = $index;
            }
        }
    } catch (Throwable $e) {
        error_clear_last();
        deleteJson(500, ['success' => false, 'description' => 'Cannot check recent uploads.']);
    }

    deleteJson(200, ['success' => true, 'active' => $active]);
}

/**
 * Refuses delete requests made by another site (CSRF).
 */
function deleteCrossOrigin(array $config): void
{
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return;
    }
    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
    if ($originHost === '') {
        return;
    }
    $ownHosts = [
        strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')),
        strtolower((string) ($config['DOMAIN'] ?? '')),
    ];
    foreach ($ownHosts as $host) {
        if ($host !== '' && $originHost === $host) {
            return;
        }
    }
    deleteJson(403, ['success' => false, 'description' => 'Cross-site requests are not allowed.']);
}

$config = deleteConfig();
deleteCrossOrigin($config);

if (
    strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' &&
    ($_POST['action'] ?? null) === 'check_recent'
) {
    deleteCheckRecent($config);
}

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$token = trim($token);
if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    deleteJson(400, ['success' => false, 'description' => 'Invalid delete token.']);
}

if (deleteRateLimited()) {
    deleteJson(429, ['success' => false, 'description' => 'Too many delete attempts, please wait a minute.']);
}

$db = deleteDb($config);
if ($db === null) {
    deleteJson(500, ['success' => false, 'description' => 'Cannot reach the database.']);
}

$filename = '';
try {
    $stmt = $db->prepare('SELECT filename FROM uguu_deletes WHERE token = :t');
    $stmt->execute([':t' => hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row) && isset($row['filename'])) {
        $filename = (string) $row['filename'];
    }
} catch (Throwable $e) {
    error_clear_last();
    deleteJson(500, ['success' => false, 'description' => 'Cannot look up the delete token.']);
}

if ($filename === '' || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, '..')) {
    deleteJson(404, ['success' => false, 'description' => 'Unknown or already used delete token.']);
}

$isPost = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';

if (!$isPost) {
    // A link that can be shared: it shows what would be deleted and asks for
    // a confirmation, so opening it never deletes anything by accident.
    header('Content-Type: text/html; charset=utf-8');
    $safe = htmlspecialchars($filename, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="theme-color" content="#e7e5dd">'
        . '<meta name="robots" content="noindex,nofollow">'
        . '<link rel="stylesheet" href="/fonts.css">'
        . '<title>Delete this file?</title>'
        . '<script>(function(){try{var t=localStorage.getItem("uguu-theme");if(t!=="dark"&&t!=="light"){t=window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";}document.documentElement.dataset.theme=t;var m=document.querySelector("meta[name=theme-color]");if(m)m.content=t==="dark"?"#1b1d22":"#e7e5dd";}catch(e){}})();</script>'
        . '<style>'
        . ':root{color-scheme:light;--bg:#f7f5ef;--text:#22261f;--surface:#fffdf8;--border:rgba(34,38,31,.16);--accent:#c85c86;--accent-text:#fff}'
        . ':root[data-theme="dark"]{color-scheme:dark;--bg:#1b1d22;--text:#ece9e1;--surface:#272a31;--border:rgba(236,233,225,.16);--accent:#e18cac;--accent-text:#1b1d22}'
        . 'body{margin:4rem auto;max-width:34rem;padding:0 1rem;background:var(--bg);color:var(--text);font-family:"Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif}'
        . 'code{background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:.15rem .4rem;font-family:"UD Digi Kyokasho N-R","Courier New",Courier,monospace}'
        . 'button{padding:.6rem 1.1rem;border-radius:6px;border:1px solid var(--accent);background:var(--accent);color:var(--accent-text);font:inherit;font-weight:600;cursor:pointer}'
        . 'button.theme-toggle{background:transparent;color:var(--text);border-color:var(--border);font-size:.85em;margin-bottom:1.5rem}'
        . '</style></head><body>'
        . '<button class="theme-toggle" id="theme-toggle" type="button">dark mode</button>'
        . '<h1>Delete this file?</h1>'
        . '<p><code>' . $safe . '</code> will be removed from the server, permanently.</p>'
        . '<form method="post" action="delete.php">'
        . '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">'
        . '<button type="submit">Yes, delete it</button></form>'
        . '<script>(function(){var b=document.getElementById("theme-toggle");function sync(){b.textContent=document.documentElement.dataset.theme==="dark"?"light mode":"dark mode";}sync();b.addEventListener("click",function(){var t=document.documentElement.dataset.theme==="dark"?"light":"dark";document.documentElement.dataset.theme=t;try{localStorage.setItem("uguu-theme",t);}catch(e){}var m=document.querySelector("meta[name=theme-color]");if(m)m.content=t==="dark"?"#1b1d22":"#e7e5dd";sync();});})();</script>'
        . '</body></html>';
    exit;
}

$filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
$deleted = false;
try {
    $path = $filesRoot . $filename;
    if (is_file($path)) {
        $deleted = @unlink($path);
    }
    // The file is gone, so its bookkeeping goes too.
    $stmt = $db->prepare('DELETE FROM files WHERE filename = :f');
    $stmt->execute([':f' => $filename]);
    $stmt = $db->prepare('DELETE FROM uguu_deletes WHERE token = :t');
    $stmt->execute([':t' => hash('sha256', $token)]);
    try {
        $stmt = $db->prepare('DELETE FROM uguu_admin_uploads WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
    } catch (Throwable $e) {
        // The dashboard table is created on the first post-install upload.
        error_clear_last();
    }
} catch (Throwable $e) {
    error_clear_last();
    deleteJson(500, ['success' => false, 'description' => 'Cannot delete the file.']);
}

error_clear_last();
deleteJson(200, ['success' => true, 'deleted' => $filename]);
