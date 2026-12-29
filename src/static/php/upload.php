<?php

declare(strict_types=1);

/*
 * Uguu upload endpoint.
 *
 * Handles regular multipart uploads and resumable chunked uploads. All
 * validation, rate limiting, storage, naming and database work lives in
 * Pomf\Uguu\Classes; this file only adapts HTTP input and output.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\ChunkUpload;
use Pomf\Uguu\Classes\ClientIp;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Connector;
use Pomf\Uguu\Classes\DeleteToken;
use Pomf\Uguu\Classes\HttpException;
use Pomf\Uguu\Classes\Response;
use Pomf\Uguu\Classes\Upload;

function uguuJson(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function uguuRejectCrossOrigin(array $config): void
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
        strtolower((string) ($config['FILE_DOMAIN'] ?? '')),
        strtolower((string) ($config['DOMAIN'] ?? '')),
    ];
    foreach ($ownHosts as $host) {
        if ($host !== '' && $originHost === $host) {
            return;
        }
    }
    throw new HttpException(403, 'Cross-site uploads are not allowed.');
}

function uguuRecordMeta(\PDO $db, string $filename, int $size, string $originalName, string $clientMime): void
{
    $originalName = basename(str_replace('\\', '/', $originalName));
    $originalName = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $originalName));
    $stmt = $db->prepare(
        'INSERT OR REPLACE INTO uguu_admin_uploads ' .
        '(filename, uploaded_at, size, original_name, client_mime) VALUES (:f, :t, :s, :n, :m)'
    );
    $stmt->execute([
        ':f' => $filename,
        ':t' => time(),
        ':s' => max(0, $size),
        ':n' => $originalName !== '' ? substr($originalName, 0, 255) : null,
        ':m' => $clientMime !== '' ? substr($clientMime, 0, 127) : null,
    ]);
}

function uguuExpireInput(): string
{
    $meta = json_decode((string) ($_POST['uguu_chunk'] ?? ''), true);
    $candidates = [
        $_POST['expire'] ?? null,
        $_GET['expire'] ?? null,
        is_array($meta) ? ($meta['expire'] ?? null) : null,
    ];
    foreach ($candidates as $value) {
        if ($value !== null && $value !== '') {
            if (!is_string($value)) {
                throw new HttpException(400, 'Invalid expiry duration.');
            }
            return $value;
        }
    }
    return '';
}

function handleFiles(string $outputFormat, array $files, array $originalMeta = [], ?int $expireTtl = null): array
{
    $config = Config::load();
    if ($expireTtl !== null) {
        $config['_upload_expire_ttl'] = $expireTtl;
    }
    $connector = new Connector($config, new Response($outputFormat));
    $upload = new Upload($outputFormat, $connector);
    $filesInfo = $upload->reFiles($files);
    $fCount = count($filesInfo);
    foreach ($filesInfo as $info) {
        $upload->FILE_INFO = $info;
        $upload->validate();
    }
    $upload->fingerPrint($fCount, (int) array_sum(array_column($filesInfo, 'SIZE')));
    $upload->checkRateLimit();

    $db = $connector->db;
    $tokens = new DeleteToken($db);
    $res = [];
    foreach ($filesInfo as $i => $info) {
        $upload->FILE_INFO = $info;
        $entry = $upload->uploadFile();
        $filename = (string) $entry['filename'];

        try {
            uguuRecordMeta(
                $db->DB,
                $filename,
                (int) $entry['size'],
                (string) ($originalMeta['name'][$i] ?? ''),
                (string) ($originalMeta['type'][$i] ?? '')
            );
        } catch (Throwable) {
            // Metadata is best-effort; never fail a completed upload.
        }

        // With anti-dupe enabled an identical file maps to the original
        // uploader's filename; only that uploader may hold its delete token.
        if (!($config['ANTI_DUPE'] && $entry['dupe'])) {
            try {
                $token = $tokens->issue($filename);
                $entry['delete'] = [
                    'token' => $token,
                    'url' => 'https://' . $config['DOMAIN'] . '/delete.php?token=' . $token,
                ];
            } catch (Throwable) {
                // A missing delete token must not turn a successful upload into a 500.
            }
        }
        $res[] = $entry;
    }
    if ($res !== []) {
        $connector->response->send($res);
    }
    return $res;
}

function uguuFirstFile(array $files): array
{
    if (isset($files['tmp_name']) && is_array($files['tmp_name'])) {
        $errors = (array) ($files['error'] ?? []);
        $sizes = (array) ($files['size'] ?? []);
        $tmpNames = (array) $files['tmp_name'];
        return [
            'error' => (int) ($errors[0] ?? UPLOAD_ERR_NO_FILE),
            'size' => (int) ($sizes[0] ?? 0),
            'tmp_name' => (string) ($tmpNames[0] ?? ''),
        ];
    }
    return $files;
}

function handleChunkedUpload(string $outputFormat, ?int $expireTtl = null): void
{
    $config = Config::load();
    $chunk = new ChunkUpload($config, ClientIp::trusted());
    $out = $chunk->handle($_POST, uguuFirstFile($_FILES['files'] ?? []));

    if (isset($out['chunk'])) {
        uguuJson(200, ['success' => true, 'chunk' => $out['chunk']]);
    }
    if (isset($out['result'])) {
        uguuJson(200, $out['result']);
    }

    $file = $out['file'];
    $dir = (string) $file['dir'];
    register_shutdown_function(static function () use ($dir): void {
        ChunkUpload::pruneParts($dir);
    });

    $_FILES['files'] = [
        'name' => [$file['name']],
        'type' => [$file['type']],
        'tmp_name' => [$file['tmp_name']],
        'error' => [UPLOAD_ERR_OK],
        'size' => [$file['size']],
    ];
    $res = handleFiles($outputFormat, $_FILES['files'], [
        'name' => [$file['name']],
        'type' => [$file['type']],
    ], $expireTtl);
    $chunk->rememberResult($dir, ['success' => true, 'files' => $res]);
    ChunkUpload::pruneParts($dir);
}

try {
    $config = Config::load();
    uguuRejectCrossOrigin($config);

    $resType = (string) ($_GET['output'] ?? '');
    $resType = $resType !== '' ? strtolower((string) preg_replace('/[^a-zA-Z]/', '', $resType)) : 'json';

    // Parse and cap the requested TTL before any upload or chunk is stored.
    $expireInput = uguuExpireInput();
    $expireTtl = $expireInput === ''
        ? Config::expireSeconds($config)
        : Config::parseExpiry($expireInput, $config);

    if (isset($_POST['uguu_chunk'])) {
        handleChunkedUpload($resType, $expireTtl);
    } else {
        if (!isset($_FILES['files']) || empty($_FILES['files'])) {
            throw new HttpException(400, 'No input file(s)');
        }
        handleFiles($resType, $_FILES['files'], [
            'name' => (array) ($_FILES['files']['name'] ?? []),
            'type' => (array) ($_FILES['files']['type'] ?? []),
        ], $expireTtl);
    }

    // Safety net in addition to the scheduled expiry/cluster CronJob.
    if (random_int(1, 100) === 1) {
        try {
            (new ChunkUpload($config, ClientIp::trusted()))->gc();
        } catch (Throwable) {
            // GC must never affect an upload response.
        }
    }
} catch (HttpException $e) {
    (new Response($resType ?? 'json'))->error($e->status, $e->getMessage());
} catch (Throwable $e) {
    error_log('Uguu upload error: ' . $e->getMessage());
    (new Response($resType ?? 'json'))->error(500, 'Server error.');
}
