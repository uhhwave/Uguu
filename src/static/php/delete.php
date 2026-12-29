<?php

declare(strict_types=1);

/*
 * Delete-by-token endpoint.
 *
 * GET  delete.php?token=<token>  -> confirmation page (deletes nothing)
 * POST delete.php  token=<token>  -> deletes the file, answers with JSON
 * POST delete.php  action=check_recent&tokens[]=... -> checks which recent tokens are live
 *
 * Only the SHA-256 of a 256-bit random token is stored; attempts are rate
 * limited per IP in APCu with separate buckets for checks and deletions.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\ClientIp;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\DeleteToken;
use Pomf\Uguu\Classes\HttpException;
use Pomf\Uguu\Classes\RateLimiter;
use Pomf\Uguu\Classes\SecurityHeaders;

function deleteJson(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    SecurityHeaders::apply('api');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function deleteOrigin(array $config): void
{
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return;
    }
    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
    if ($originHost === '') {
        return;
    }
    foreach ([$_SERVER['HTTP_HOST'] ?? '', $config['DOMAIN'] ?? ''] as $host) {
        if ($host !== '' && $originHost === strtolower((string) $host)) {
            return;
        }
    }
    throw new HttpException(403, 'Cross-site requests are not allowed.');
}

function deleteLimited(string $bucket, int $max): bool
{
    return !RateLimiter::apcuAllow($bucket, ClientIp::trusted(), $max, 60);
}

try {
    $config = Config::load();
    deleteOrigin($config);
    $db = new Database($config);
    $tokens = new DeleteToken($db);
    $filesRoot = $config['FILES_ROOT'];
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($method === 'POST' && ($_POST['action'] ?? null) === 'check_recent') {
        $rawTokens = $_POST['tokens'] ?? null;
        if (!is_array($rawTokens) || count($rawTokens) > 8) {
            throw new HttpException(400, 'Invalid recent upload check.');
        }
        $valid = [];
        foreach (array_values($rawTokens) as $token) {
            if (!is_string($token) || !DeleteToken::validToken($token)) {
                throw new HttpException(400, 'Invalid recent upload check.');
            }
            $valid[] = $token;
        }
        if (deleteLimited('delete_check', 60)) {
            throw new HttpException(429, 'Too many delete checks, please wait a minute.');
        }
        deleteJson(200, [
            'success' => true,
            'active' => $valid === [] ? [] : $tokens->activeIndexes($valid, $filesRoot),
        ]);
    }

    $token = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
    if (!DeleteToken::validToken($token)) {
        throw new HttpException(400, 'Invalid delete token.');
    }
    if (deleteLimited('delete', 30)) {
        throw new HttpException(429, 'Too many delete attempts, please wait a minute.');
    }

    $filename = $tokens->filenameFor($token);
    if ($filename === null) {
        throw new HttpException(404, 'Unknown or already used delete token.');
    }

    if ($method !== 'POST') {
        $nonce = SecurityHeaders::nonce();
        SecurityHeaders::apply('nonce', $nonce);
        header('Content-Type: text/html; charset=utf-8');
        $safe = htmlspecialchars($filename, ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width,initial-scale=1">' .
            '<meta name="color-scheme" content="light dark"><meta name="theme-color" content="#e7e5dd">' .
            '<meta name="robots" content="noindex,nofollow,noarchive">' .
            '<title>Delete this file? ~ uguu</title>' .
            '<link rel="stylesheet" href="/fonts.css">' .
            '<link rel="stylesheet" href="/uguu.min.css">' .
            '<style nonce="' . $nonce . '">' .
            'body{margin:4rem auto;max-width:34rem;padding:0 1rem;background:var(--wave-bg,#f7f5ef);color:var(--wave-text,#22261f);font-family:"Neue Haas Display","Helvetica Neue",Helvetica,Arial,sans-serif}' .
            'code{background:var(--wave-surface,#fffdf8);border:1px solid var(--wave-border,rgba(34,38,31,.16));border-radius:6px;padding:.15rem .4rem}' .
            'button{padding:.6rem 1.1rem;border-radius:6px;border:1px solid var(--wave-accent,#c85c86);background:var(--wave-accent,#c85c86);color:#fff;font:inherit;font-weight:600;cursor:pointer}' .
            '</style></head><body><main><h1>Delete this file?</h1>' .
            '<p><code>' . $safe . '</code> will be removed from the server, permanently.</p>' .
            '<form method="post" action="/delete.php">' .
            '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">' .
            '<button type="submit">Yes, delete it</button></form>' .
            '<p><a href="/">back to uploads</a></p></main></body></html>';
        exit;
    }

    $path = $filesRoot . $filename;
    clearstatcache(true, $path);
    if (is_file($path) && !@unlink($path)) {
        throw new HttpException(500, 'Cannot delete the file.');
    }

    $db->transaction(function (\PDO $pdo) use ($filename, $token): void {
        $stmt = $pdo->prepare('DELETE FROM files WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
        $stmt = $pdo->prepare('DELETE FROM uguu_deletes WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
        try {
            $stmt = $pdo->prepare('DELETE FROM uguu_admin_uploads WHERE filename = :f');
            $stmt->execute([':f' => $filename]);
        } catch (Throwable) {
            // Metadata table is optional on legacy installs.
        }
    });

    deleteJson(200, ['success' => true, 'deleted' => $filename]);
} catch (HttpException $e) {
    deleteJson($e->status, ['success' => false, 'description' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Uguu delete error: ' . $e->getMessage());
    deleteJson(500, ['success' => false, 'description' => 'Cannot delete the file.']);
}
