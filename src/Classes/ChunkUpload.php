<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * Chunk staging, assembly, idempotent resume and garbage collection.
 *
 * Cloudflare caps request bodies near 100 MB, so large uploads arrive in
 * pieces under FILES_ROOT/.chunks/<id>. Staging directories are private to
 * nginx (dotfile rule) and owned by a keyed hash of the client IP.
 */
final class ChunkUpload
{
    private const SESSION_TTL = 86400;

    private string $chunksRoot;
    private string $waveChunksRoot;

    public function __construct(
        private readonly array $CONFIG,
        private readonly string $clientIp,
    ) {
        $root = rtrim((string) ($CONFIG['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
        $this->chunksRoot = $root . '.chunks';
        $this->waveChunksRoot = $root . '.wave-chunks';
    }

    public function chunksRoot(): string
    {
        return $this->chunksRoot;
    }

    public function waveChunksRoot(): string
    {
        return $this->waveChunksRoot;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $file PHP $_FILES entry for one chunk
     * @param callable(string, string): bool|null $mover
     * @return array<string, mixed> ['chunk'=>...] for intermediate chunks,
     *                              ['file'=>...] for a newly assembled upload,
     *                              ['result'=>...] when a finished upload is retried
     */
    public function handle(array $post, array $file, ?callable $mover = null): array
    {
        $meta = json_decode((string) ($post['uguu_chunk'] ?? ''), true);
        if (!is_array($meta)) {
            throw new HttpException(400, 'Invalid chunk metadata');
        }
        $id = (string) ($meta['id'] ?? '');
        $index = (int) ($meta['index'] ?? -1);
        $total = (int) ($meta['total'] ?? 0);
        $size = (int) ($meta['size'] ?? 0);
        $maxBytes = ((int) ($this->CONFIG['max_upload_size'] ?? 200)) * 1024 * 1024;

        if (!preg_match('/^[a-f0-9]{16,64}$/', $id) || $total < 1 || $total > 200 ||
            $index < 0 || $index >= $total) {
            throw new HttpException(400, 'Invalid chunk metadata');
        }
        if ($size < 1 || $size > $maxBytes) {
            throw new HttpException(413, 'File too big!');
        }

        $name = self::cleanName((string) ($meta['name'] ?? 'file'));
        $type = (string) ($meta['type'] ?? 'application/octet-stream');
        if (preg_match('#^[A-Za-z0-9.+-]{1,64}/[A-Za-z0-9.+-]{1,64}$#', $type) !== 1) {
            $type = 'application/octet-stream';
        }

        if (!RateLimiter::apcuAllow('chunks', $this->clientIp, 60, 60)) {
            throw new HttpException(429, 'Too many chunk requests, please wait a minute.');
        }

        $chunkError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $chunkSize = (int) ($file['size'] ?? 0);
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($chunkError !== UPLOAD_ERR_OK || $chunkSize < 1 || $tmpName === '') {
            throw new HttpException(400, 'No chunk data');
        }
        $maxChunkBytes = 95 * 1024 * 1024;
        if ($chunkSize > $maxChunkBytes) {
            throw new HttpException(413, 'Chunk too big, split the file into smaller pieces.');
        }

        // Only reserve space for the file itself plus a modest staging margin.
        $free = @disk_free_space(rtrim((string) ($this->CONFIG['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/');
        if ($free !== false && $free < ($size + 64 * 1024 * 1024)) {
            throw new HttpException(507, 'Not enough storage space right now.');
        }

        $dir = $this->chunksRoot . '/' . $id;
        if (!is_dir($dir)) {
            $ownerHash = hash_hmac('sha256', $this->clientIp, ClientIp::secret($this->CONFIG));
            $activeSessions = 0;
            foreach (is_dir($this->chunksRoot) ? scandir($this->chunksRoot) ?: [] : [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $ownerPath = $this->chunksRoot . '/' . $entry . '/.owner';
                if (is_file($ownerPath) && trim((string) @file_get_contents($ownerPath)) === $ownerHash) {
                    $activeSessions++;
                }
            }
            if ($activeSessions >= 5) {
                throw new HttpException(429, 'Too many unfinished uploads, please finish or wait.');
            }
            if (!mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new HttpException(500, 'Cannot create chunk directory');
            }
        }

        $lock = fopen($dir . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new HttpException(500, 'Cannot lock chunk directory');
        }
        try {
            $metaFile = $dir . '/meta.json';
            $expected = ['total' => $total, 'size' => $size, 'name' => $name, 'type' => $type];
            if (is_file($metaFile)) {
                $stored = json_decode((string) @file_get_contents($metaFile), true);
                if (!is_array($stored) ||
                    (int) ($stored['total'] ?? -1) !== $total ||
                    (int) ($stored['size'] ?? -1) !== $size ||
                    (string) ($stored['name'] ?? '') !== $name) {
                    throw new HttpException(409, 'Chunk upload metadata changed');
                }
            } elseif (@file_put_contents($metaFile, json_encode($expected), LOCK_EX) === false) {
                throw new HttpException(500, 'Cannot write chunk metadata');
            }

            $ownerHash = hash_hmac('sha256', $this->clientIp, ClientIp::secret($this->CONFIG));
            $ownerFile = $dir . '/.owner';
            if (is_file($ownerFile)) {
                if (trim((string) @file_get_contents($ownerFile)) !== $ownerHash) {
                    throw new HttpException(403, 'Chunk upload belongs to someone else.');
                }
            } elseif (@file_put_contents($ownerFile, $ownerHash, LOCK_EX) === false) {
                throw new HttpException(500, 'Cannot write chunk metadata');
            }

            $resultFile = $dir . '/result.json';
            if (is_file($resultFile)) {
                $result = json_decode((string) @file_get_contents($resultFile), true);
                if (is_array($result)) {
                    return ['result' => $result];
                }
            }

            $existingBytes = 0;
            $partExists = false;
            foreach (scandir($dir) ?: [] as $entry) {
                if (preg_match('/^(\d+)\.part$/', $entry, $m) !== 1) {
                    continue;
                }
                if ((int) $m[1] === $index) {
                    $partExists = true;
                    continue;
                }
                $existingBytes += (int) @filesize($dir . '/' . $entry);
            }
            if (!$partExists && $existingBytes + $chunkSize > $size) {
                self::removeDir($dir);
                throw new HttpException(413, 'File too big!');
            }

            $part = $dir . '/' . $index . '.part';
            $mover ??= static fn (string $src, string $dest): bool =>
                is_uploaded_file($src) && move_uploaded_file($src, $dest);
            if (!$partExists && !$mover($tmpName, $part)) {
                throw new HttpException(500, 'Cannot store chunk');
            }

            $present = 0;
            for ($i = 0; $i < $total; $i++) {
                if (is_file($dir . '/' . $i . '.part')) {
                    $present++;
                }
            }
            if ($present < $total) {
                return ['chunk' => ['received' => $present, 'total' => $total]];
            }

            $assembled = $dir . '/assembled.tmp';
            $out = @fopen($assembled, 'wb');
            if ($out === false) {
                throw new HttpException(500, 'Cannot assemble file');
            }
            try {
                for ($i = 0; $i < $total; $i++) {
                    $partPath = $dir . '/' . $i . '.part';
                    if (!is_file($partPath)) {
                        throw new HttpException(400, 'Cannot assemble file, a chunk is missing');
                    }
                    $in = @fopen($partPath, 'rb');
                    if ($in === false) {
                        throw new HttpException(500, 'Cannot read chunk');
                    }
                    try {
                        while (!feof($in)) {
                            $buf = fread($in, 4 * 1024 * 1024);
                            if ($buf === false) {
                                throw new HttpException(500, 'Cannot read chunk');
                            }
                            if ($buf === '' || fwrite($out, $buf) === false) {
                                break;
                            }
                        }
                    } finally {
                        fclose($in);
                    }
                }
            } finally {
                fclose($out);
            }

            clearstatcache(true, $assembled);
            if ((int) @filesize($assembled) !== $size) {
                self::removeDir($dir);
                throw new HttpException(400, 'Size mismatch');
            }

            return [
                'file' => [
                    'tmp_name' => $assembled,
                    'name' => $name,
                    'type' => $type,
                    'size' => $size,
                    'dir' => $dir,
                ],
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function rememberResult(string $dir, array $result): void
    {
        @file_put_contents($dir . '/result.json', json_encode($result), LOCK_EX);
    }

    /** Remove bulky part/assembled files, keeping the small result marker for retries. */
    public static function pruneParts(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === 'assembled.tmp' || preg_match('/^\d+\.part$/', $entry) === 1) {
                @unlink($dir . '/' . $entry);
            }
        }
    }

    public function gc(int $maxAge = self::SESSION_TTL): int
    {
        $removed = 0;
        $cutoff = time() - max(60, $maxAge);
        foreach ([$this->chunksRoot, $this->waveChunksRoot] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            foreach (scandir($root) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $dir = $root . '/' . $entry;
                if (!is_dir($dir)) {
                    continue;
                }
                clearstatcache(true, $dir);
                $mtime = @filemtime($dir);
                if ($mtime !== false && $mtime < $cutoff) {
                    self::removeDir($dir);
                    $removed++;
                }
            }
        }
        return $removed;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }
        return substr($name, 0, 200);
    }
}
