<?php

/*
 * Uguu
 *
 * @copyright Copyright (c) 2022-2024 Go Johansson (nokonoko) <neku@pomf.se>
 *
 * Note that this was previously distributed under the MIT license 2015-2022.
 *
 * If you are a company that wants to use Uguu I urge you to contact me to
 * solve any potential license issues rather then using pre-2022 code.
 *
 * A special thanks goes out to the open source community around the world
 * for supporting and being the backbone of projects like Uguu.
 *
 * This project can be found at <https://github.com/nokonoko/Uguu>.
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
 * wavee.ovh patch: chunked uploads.
 *
 * Cloudflare refuses request bodies larger than 100 MB, so the browser splits
 * big files into 90 MB chunks. The chunks are stored next to the uploads and
 * stitched back together here; the finished file is then handed to Uguu's
 * normal upload path, so filtering, hashing, naming and the database all work
 * exactly like they do for a regular upload.
 *
 * Every upload also gets a secret delete token (see delete.php), so the
 * uploader can take the file down again.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\Upload;
use Pomf\Uguu\Classes\Response;

function handleFiles(string $outputFormat, array $files): array
{
    $originalNames = isset($files['name']) ? (array) $files['name'] : [];
    $clientMimes = isset($files['type']) ? (array) $files['type'] : [];
    $upload = new Upload($outputFormat);
    $files = $upload->reFiles($files);
    $fCount = count($files);
    $upload->fingerPrint($fCount);
    $res = [];
    $i = 0;
    while ($i < $fCount) {
        $upload->FILE_INFO = $files[$i];
        $entry = $upload->uploadFile();
        $filename = (string) ($entry['filename'] ?? '');
        if ($filename !== '' && !empty($entry['url'])) {
            uguuRecordUploadMeta(
                $filename,
                (int) ($entry['size'] ?? $files[$i]['size'] ?? 0),
                (string) ($originalNames[$i] ?? ''),
                (string) ($clientMimes[$i] ?? '')
            );
        }
        // Every upload gets a delete token so the uploader can take the file
        // down again. Only the hash of the token is stored, and the token is
        // useless without the file name it was issued for.
        $token = uguuIssueDeleteToken($filename);
        if ($token !== null) {
            $domain = (string) (uguuConfig()['DOMAIN'] ?? '');
            $entry['delete'] = [
                'token' => $token,
                'url'   => 'https://' . $domain . '/delete.php?token=' . $token,
            ];
        }
        $res[] = $entry;
        $i++;
    }
    if (!empty($res)) {
        $upload->send($res);
    }
    return $res;
}

/**
 * Reads the Uguu configuration.
 *
 * @return array
 */
function uguuConfig(): array
{
    $raw = @file_get_contents(__DIR__ . '/../config.json');
    $config = json_decode((string) $raw, true);
    return is_array($config) ? $config : [];
}

/**
 * Sends a plain JSON response and stops.
 *
 * @param int $status
 * @param array $payload
 */
function uguuJson(int $status, array $payload): void
{
    // Uguu's shutdown handler turns anything in error_get_last() into a 500,
    // so clear warnings from our own file operations before we answer.
    error_clear_last();
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Runs a callback without PHP raising warnings.
 *
 * Uguu installs an error handler that turns every warning into a 500 page,
 * and a shutdown handler that does the same for anything that went wrong
 * during the request. Our own file operations are checked by hand, so a
 * warning here must not turn a finished upload into an error.
 *
 * @param callable $callback
 *
 * @return mixed
 */
function uguuQuietly(callable $callback)
{
    set_error_handler(static fn(): bool => true);
    try {
        return $callback();
    } finally {
        restore_error_handler();
    }
}

/**
 * The IP of the uploader, as seen by the application.
 *
 * @return string
 */
function uguuClientIp(): string
{
    // nginx is configured with realip (X-Real-IP from Traefik/Cloudflare), so
    // REMOTE_ADDR is already the client for traffic that came through the edge.
    // The forwarded headers are only fallbacks; every candidate is validated so
    // a malformed header cannot end up in a rate-limit key or a file path.
    $candidates = [
        $_SERVER['REMOTE_ADDR'] ?? '',
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_REAL_IP'] ?? '',
    ];
    foreach ($candidates as $candidate) {
        $ip = trim((string) $candidate);
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
    }
    return 'unknown';
}

/**
 * Limits how many chunk requests one IP may make per minute.
 *
 * Without this, the staging area could be filled far faster than the regular
 * upload rate limit allows.
 *
 * @return bool true when the request may proceed
 */
function uguuChunkRateLimit(): bool
{
    return uguuApcuCount('uguu_chunks_', 60);
}


/**
 * Counts requests per minute per IP in APCu.
 *
 * @param string $keyPrefix
 * @param int    $maxPerMinute
 *
 * @return bool true when the request may proceed
 */
function uguuApcuCount(string $keyPrefix, int $maxPerMinute): bool
{
    if (!function_exists('apcu_fetch') || !apcu_enabled()) {
        return true;
    }
    $key = $keyPrefix . substr(hash('xxh3', uguuClientIp()), 0, 16);
    $count = (int) apcu_fetch($key);
    if ($count >= $maxPerMinute) {
        return false;
    }
    apcu_store($key, $count + 1, 60);
    return true;
}

/**
 * Opens the Uguu SQLite database for the delete-token table, or null when the
 * database is unavailable.
 *
 * @param array $config
 *
 * @return PDO|null
 */
function uguuDb(array $config): ?PDO
{
    $path = (string) ($config['DB_PATH'] ?? '/var/www/db/uguu.sq3');
    if ($path === '' || !is_file($path)) {
        return null;
    }
    try {
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT          => 5,
        ]);
    } catch (Throwable $e) {
        error_clear_last();
        return null;
    }
    // The delete-token table is additive as well: it maps a one-way hash of a
    // secret token to the file it may delete.
    try {
        // sql directly cause fuck this i don't want to use an orm 
        $db->exec(
            'CREATE TABLE IF NOT EXISTS uguu_deletes (' .
            'token TEXT PRIMARY KEY, filename TEXT NOT NULL, created INTEGER NOT NULL)'
        );
    } catch (Throwable $e) {
        error_clear_last();
        return null;
    }
    return $db;
}


/**
 * Issues a delete token for a freshly uploaded file.
 *
 * The token is 32 random bytes as hex. Only its SHA-256 is stored, so the
 * database cannot be used to delete anything: the raw token lives with the
 * uploader (and in their browser's local list) only.
 *
 * @param string $filename
 *
 * @return string|null the token, or null when it could not be stored
 */
function uguuIssueDeleteToken(string $filename): ?string
{
    // The file name is generated by Uguu, so it is a plain name. Reject
    // anything that could escape the storage directory all the same.
    if ($filename === '' || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, '..')) {
        return null;
    }
    $config = uguuConfig();
    $db = uguuDb($config);
    if ($db === null) {
        return null;
    }
    try {
        $token = bin2hex(random_bytes(32));
        $stmt = $db->prepare(
            'INSERT OR REPLACE INTO uguu_deletes (token, filename, created) VALUES (:t, :f, :c)'
        );
        $stmt->execute([
            ':t' => hash('sha256', $token),
            ':f' => $filename,
            ':c' => time(),
        ]);
        return $token;
    } catch (Throwable $e) {
        error_clear_last();
        return null;
    }
}

/**
 * Stores short-lived metadata for the private admin dashboard.
 * Only the original name, client MIME type and size are kept; uploader IPs are
 * deliberately not recorded. Failures must never turn a successful upload into
 * an error.
 *
 * @param string $filename
 * @param int    $size
 * @param string $originalName
 * @param string $clientMime
 */
function uguuRecordUploadMeta(string $filename, int $size, string $originalName, string $clientMime): void
{
    if ($filename === '' || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, '..')) {
        return;
    }

    $db = uguuDb(uguuConfig());
    if ($db === null) {
        return;
    }
    try {
        // One row per stored upload. Older builds also kept the uploader IP;
        // the migration below removes that column entirely.
        $db->exec(
            'CREATE TABLE IF NOT EXISTS uguu_admin_uploads (' .
            'filename TEXT PRIMARY KEY, uploaded_at INTEGER NOT NULL, size INTEGER NOT NULL, ' .
            'original_name TEXT, client_mime TEXT)'
        );
        $columns = [];
        foreach ($db->query('PRAGMA table_info(uguu_admin_uploads)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[(string) $column['name']] = true;
        }
        if (!isset($columns['original_name'])) {
            $db->exec('ALTER TABLE uguu_admin_uploads ADD COLUMN original_name TEXT');
        }
        if (!isset($columns['client_mime'])) {
            $db->exec('ALTER TABLE uguu_admin_uploads ADD COLUMN client_mime TEXT');
        }
        if (isset($columns['ip'])) {
            // Drop the old IP column and its stored values. Rebuilding is the
            // portable way to remove a column in SQLite.
            $db->beginTransaction();
            try {
                $db->exec(
                    'CREATE TABLE uguu_admin_uploads_clean (' .
                    'filename TEXT PRIMARY KEY, uploaded_at INTEGER NOT NULL, size INTEGER NOT NULL, ' .
                    'original_name TEXT, client_mime TEXT)'
                );
                $db->exec(
                    'INSERT OR REPLACE INTO uguu_admin_uploads_clean ' .
                    '(filename, uploaded_at, size, original_name, client_mime) ' .
                    'SELECT filename, uploaded_at, size, original_name, client_mime FROM uguu_admin_uploads'
                );
                $db->exec('DROP TABLE uguu_admin_uploads');
                $db->exec('ALTER TABLE uguu_admin_uploads_clean RENAME TO uguu_admin_uploads');
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        $table = $db->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'uguu_admin_removals'"
        );
        $table->execute();
        if ($table->fetchColumn() !== false) {
            $stmt = $db->prepare('DELETE FROM uguu_admin_removals WHERE filename = :f');
            $stmt->execute([':f' => $filename]);
        }
        $stmt = $db->prepare(
            'INSERT OR REPLACE INTO uguu_admin_uploads ' .
            '(filename, uploaded_at, size, original_name, client_mime) ' .
            'VALUES (:f, :t, :s, :n, :m)'
        );
        $originalName = basename(str_replace('\\', '/', $originalName));
        $originalName = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $originalName));
        $stmt->execute([
            ':f' => $filename,
            ':t' => time(),
            ':s' => max(0, $size),
            ':n' => $originalName !== '' ? substr($originalName, 0, 255) : null,
            ':m' => $clientMime !== '' ? substr($clientMime, 0, 127) : null,
        ]);
    } catch (Throwable $e) {
        error_clear_last();
    }
}

/**
 * Removes a chunk directory and everything in it.
 *
 * @param string $dir
 */
function uguuRemoveChunkDir(string $dir): void
{
    uguuQuietly(static function () use ($dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path)) {
                    uguuRemoveChunkDir($path);
                } elseif (is_file($path) || is_link($path)) {
                    unlink($path);
                }
            }
        }
        // this is a bit of a race condition but if the directory is gone we don't care
        if (is_dir($dir)) {
            rmdir($dir);
        }
    });
}

/**
 * Handles one chunk of a chunked upload.
 *
 * @param string $outputFormat
 */
function handleChunkedUpload(string $outputFormat): void
{
    $config = uguuConfig();
    $filesRoot = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
    $maxSize = ((int) ($config['max_upload_size'] ?? 128)) * 1024 * 1024;

    // Cloudflare rejects bodies over 100 MB and the browser uses 90 MB. This
    // leaves some headroom for API clients that choose their own chunk size.
    $maxChunkBytes = 95 * 1024 * 1024;

    $meta = json_decode((string) ($_POST['uguu_chunk'] ?? ''), true);
    if (!is_array($meta)) {
        uguuJson(400, ['success' => false, 'description' => 'Invalid chunk metadata']);
    }

    $id = (string) ($meta['id'] ?? '');
    $index = (int) ($meta['index'] ?? -1);
    $total = (int) ($meta['total'] ?? 0);
    $size = (int) ($meta['size'] ?? 0);

    // Uguu only uses the name for its extension, but keep it a plain basename
    // without control characters anyway.
    $name = str_replace('\\', '/', (string) ($meta['name'] ?? 'file'));
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? 'file';
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'file';
    }
    if (strlen($name) > 200) {
        $name = substr($name, 0, 200);
    }

    $type = (string) ($meta['type'] ?? 'application/octet-stream');
    if (!preg_match('#^[A-Za-z0-9.+-]{1,64}/[A-Za-z0-9.+-]{1,64}$#', $type)) {
        $type = 'application/octet-stream';
    }
    // regex fuckup waiting to happen but the browser should never send a bad type anyway ;)
    if (!preg_match('/^[a-f0-9]{8,64}$/', $id) || $total < 1 || $total > 200 || $index < 0 || $index >= $total) {
        uguuJson(400, ['success' => false, 'description' => 'Invalid chunk metadata']);
    }
    if ($size < 1 || $size > $maxSize) {
        uguuJson(413, ['success' => false, 'description' => 'File too big!']);
    }

    $chunkError = (int) ($_FILES['files']['error'][0] ?? UPLOAD_ERR_NO_FILE);
    $chunkSize = (int) ($_FILES['files']['size'][0] ?? 0);
    $tmpName = (string) ($_FILES['files']['tmp_name'][0] ?? '');
    if ($chunkError !== UPLOAD_ERR_OK || $chunkSize < 1 || $tmpName === '' || !is_uploaded_file($tmpName)) {
        uguuJson(400, ['success' => false, 'description' => 'No chunk data']);
    }
    if ($chunkSize > $maxChunkBytes) {
        uguuJson(413, ['success' => false, 'description' => 'Chunk too big, split the file into smaller pieces.']);
    }
    if (!uguuChunkRateLimit()) {
        uguuJson(429, ['success' => false, 'description' => 'Too many chunk requests, please wait a minute.']);
    }

    // Refuse new work when the volume is nearly full: a 200 MB upload needs
    // room for the parts and an assembled copy.
    $free = @disk_free_space($filesRoot);
    if ($free !== false && $free < ($maxSize * 2 + 256 * 1024 * 1024)) {
        uguuJson(507, ['success' => false, 'description' => 'Not enough storage space right now.']);
    }

    $dir = $filesRoot . '.chunks/' . $id;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        uguuJson(500, ['success' => false, 'description' => 'Cannot create chunk directory']);
    }

    // Remember what this upload is, so a later chunk cannot change the
    // declared size or count halfway through.
    $metaFile = $dir . '/meta.json';
    if (is_file($metaFile)) {
        $stored = json_decode((string) @file_get_contents($metaFile), true);
        if (
            !is_array($stored)
            || (int) ($stored['total'] ?? -1) !== $total
            || (int) ($stored['size'] ?? -1) !== $size
        ) {
            uguuJson(409, ['success' => false, 'description' => 'Chunk upload metadata changed']);
        }
    } else {
        $written = uguuQuietly(
            static fn() => file_put_contents($metaFile, json_encode(['total' => $total, 'size' => $size]), LOCK_EX)
        );
        if ($written === false) {
            uguuJson(500, ['success' => false, 'description' => 'Cannot write chunk metadata']);
        }
    }

    // Tie all chunks of one upload to the same uploader without writing the
    // raw IP address to the staging directory. The client IP is still used
    // transiently for rate-limit keys.
    $ownerHash = hash('sha256', uguuClientIp());
    $ownerFile = $dir . '/.owner';
    if (is_file($ownerFile)) {
        $owner = @file_get_contents($ownerFile);
        if ($owner !== false && trim($owner) !== $ownerHash) {
            uguuJson(403, ['success' => false, 'description' => 'Chunk upload belongs to someone else.']);
        }
    } else {
        $written = uguuQuietly(static fn() => file_put_contents($ownerFile, $ownerHash, LOCK_EX));
        if ($written === false) {
            uguuJson(500, ['success' => false, 'description' => 'Cannot write chunk metadata']);
        }
    }

    // The parts must never add up to more than one allowed file. Without this,
    // "total" chunks of 95 MB each could fill the volume before assembly.
    $existingBytes = 0;
    $entries = uguuQuietly(static fn() => scandir($dir));
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if (preg_match('/^(\d+)\.part$/', $entry, $m) !== 1 || (int) $m[1] === $index) {
                continue;
            }
            $existingBytes += (int) uguuQuietly(static fn() => filesize($dir . '/' . $entry));
        }
    }
    if ($existingBytes + $chunkSize > $maxSize) {
        uguuRemoveChunkDir($dir);
        uguuJson(413, ['success' => false, 'description' => 'File too big!']);
    }

    $part = $dir . '/' . $index . '.part';
    $stored = uguuQuietly(static fn() => move_uploaded_file($tmpName, $part));
    error_clear_last();
    if (!$stored) {
        uguuJson(500, ['success' => false, 'description' => 'Cannot store chunk']);
    }

    // More chunks to come: acknowledge and let the browser continue.
    if ($index < $total - 1) {
        uguuJson(200, [
            'success' => true,
            'chunk' => [
                'received' => $index + 1,
                'total'    => $total,
            ],
        ]);
    }

    // Last chunk: stitch everything together and upload it as one file.
    $assembled = $dir . '/assembled.tmp';
    $assembledOk = uguuQuietly(static function () use ($dir, $total, $assembled): bool {
        $out = fopen($assembled, 'wb');
        if ($out === false) {
            return false;
        }
        for ($i = 0; $i < $total; $i++) {
            $partPath = $dir . '/' . $i . '.part';
            if (!is_file($partPath)) {
                fclose($out);
                @unlink($assembled);
                return false;
            }
            $in = fopen($partPath, 'rb');
            if ($in === false) {
                fclose($out);
                @unlink($assembled);
                return false;
            }
            // Stream through a fixed-size buffer: hashing while copying adds
            // no extra read of the file.
            while (!feof($in)) {
                $buf = fread($in, 4 * 1024 * 1024);
                if ($buf === false || $buf === '') {
                    break;
                }
                fwrite($out, $buf);
            }
            fclose($in);
        }
        fclose($out);
        return true;
    });
    if (!$assembledOk) {
        uguuJson(400, ['success' => false, 'description' => 'Cannot assemble file, a chunk is missing']);
    }
    clearstatcache(true, $assembled);
    $assembledSize = (int) filesize($assembled);
    if ($assembledSize !== $size) {
        uguuRemoveChunkDir($dir);
        uguuJson(400, ['success' => false, 'description' => 'Size mismatch']);
    }

    // Hand the finished file to Uguu's regular upload path.
    $_FILES['files'] = [
        'name'     => [$name],
        'type'     => [$type],
        'tmp_name' => [$assembled],
        'error'    => [UPLOAD_ERR_OK],
        'size'     => [$assembledSize],
    ];

    // Safety net: if the request dies halfway through, the staging directory
    // is removed anyway.
    register_shutdown_function(static function () use ($dir): void {
        uguuRemoveChunkDir($dir);
    });

    handleFiles($outputFormat, $_FILES['files']);

    // The upload is done: drop the leftovers and make sure that nothing that
    // happened on the way here is reported as a server error.
    uguuRemoveChunkDir($dir);
    error_clear_last();
}

$resType = (isset($_GET['output']) and !empty($_GET['output'])) ? strtolower(
    preg_replace('/[^a-zA-Z]/', '', $_GET['output'])
) : 'json';
$response = new Response($resType);

/**
 * Refuses uploads that another web page tried to make on behalf of a visitor.
 *
 * Browsers send an Origin header on cross-site POSTs, so a page cannot post
 * files through a visitor's browser any more (the OWASP File Upload cheat
 * sheet lists CSRF as an upload threat). API clients send no Origin header
 * at all, so the documented API keeps working.
 *
 * @param array $config
 */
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
    uguuJson(403, ['success' => false, 'description' => 'Cross-site uploads are not allowed.']);
}

uguuRejectCrossOrigin(uguuConfig());

if (isset($_POST['uguu_chunk'])) {
    // A chunked upload already ran the regular upload path for the assembled
    // file, so it must not fall through to the normal upload handling below -
    // the assembled file has been moved away by then.
    handleChunkedUpload($resType);
} else {
    if (!isset($_FILES['files']) or empty($_FILES['files'])) {
        $response->error(400, 'No input file(s)');
    }

    handleFiles($resType, $_FILES['files']);
    error_clear_last();
}
