<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * Validates, names, stores and records uploaded files.
 *
 * Errors are thrown as HttpException so the HTTP adapter can serialize them
 * in the format the client asked for (JSON, text, CSV or HTML).
 */
class Upload
{
    public array $FILE_INFO = [];
    public array $fingerPrintInfo = [];
    private Connector $connector;
    private Database $db;
    private bool $quotaChecked = false;

    public function __construct(string $outputFormat = 'json', ?Connector $connector = null)
    {
        $this->connector = $connector ?? new Connector(null, new Response($outputFormat));
        $this->db = $this->connector->db;
    }

    public function connector(): Connector
    {
        return $this->connector;
    }

    public function send(array $files): void
    {
        $this->connector->response->send($files);
    }

    public function error(int $code, string $desc): never
    {
        $this->connector->response->error($code, $desc);
    }

    public function reFiles(array $files): array
    {
        $result = [];
        foreach ($this->transposeArray($files) as $file) {
            $this->FILE_INFO = [
                'TEMP_NAME' => (string) $file['tmp_name'],
                'NAME' => strip_tags($this->checkNameLength((string) $file['name'])),
                'SIZE' => (int) $file['size'],
                'XXH' => (string) hash_file('xxh3', (string) $file['tmp_name']),
                'EXTENSION' => $this->fileExtension(
                    (string) preg_replace('/[^a-zA-Z0-9.]/', '', (string) $file['name'])
                ),
                'MIME' => $this->fileMIME((string) $file['tmp_name']),
                'DUPE' => false,
                'FILENAME' => null,
            ];
            // Anti-dupe behaviour is intentionally unchanged; disabled by default.
            if ($this->connector->CONFIG['ANTI_DUPE']) {
                $dupe = $this->db->antiDupe($this->FILE_INFO['XXH']);
                if ($dupe['result']) {
                    $this->FILE_INFO['FILENAME'] = $dupe['name'];
                    $this->FILE_INFO['DUPE'] = true;
                }
            }
            if (!$this->FILE_INFO['DUPE']) {
                $this->FILE_INFO['FILENAME'] = $this->generateName((string) $this->FILE_INFO['EXTENSION']);
            }
            $result[] = $this->FILE_INFO;
        }
        return $result;
    }

    public function transposeArray(array $inputArray): array
    {
        $transposed = [];
        foreach ($inputArray as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $transposed[$columnIndex][$rowIndex] = $value;
            }
        }
        return $transposed;
    }

    public function fingerPrint(int $filesAmount, int $totalBytes = 0): void
    {
        $ip = ClientIp::trusted();
        $ua = ClientIp::userAgent();
        $this->fingerPrintInfo = [
            'timestamp' => $this->connector->currentTime,
            'useragent' => $ua,
            'ip' => $this->connector->CONFIG['LOG_IP'] ? $ip : null,
            'ip_hash' => ClientIp::key($ip, $this->connector->CONFIG),
            'files_amount' => $filesAmount,
            'bytes' => $totalBytes,
        ];
    }

    /**
     * Charge the per-fingerprint quota once for the whole request.
     */
    public function checkRateLimit(): void
    {
        if ($this->quotaChecked || empty($this->connector->CONFIG['RATE_LIMIT'])) {
            $this->quotaChecked = true;
            return;
        }
        $config = $this->connector->CONFIG;
        $byteLimit = isset($config['RATE_LIMIT_BYTES_MB'])
            ? max(1, (int) $config['RATE_LIMIT_BYTES_MB']) * 1024 * 1024
            : null;
        $limiter = new RateLimiter($this->db);
        $allowed = $limiter->allow(
            $this->fingerPrintInfo['ip_hash'],
            max(1, (int) ($this->fingerPrintInfo['files_amount'] ?? 1)),
            max(0, (int) ($this->fingerPrintInfo['bytes'] ?? 0)),
            (int) $config['RATE_LIMIT_FILES'],
            (int) $config['RATE_LIMIT_TIMEOUT'],
            $byteLimit
        );
        $this->quotaChecked = true;
        if (!$allowed) {
            $detail = $byteLimit !== null ? 'file or size ' : '';
            throw new HttpException(
                429,
                'Rate limit, please wait ' . (int) $config['RATE_LIMIT_TIMEOUT'] .
                ' seconds before uploading again (' . $detail . 'limit reached).'
            );
        }
    }

    public function fileMIME(string $tmpName): string
    {
        $info = finfo_open(FILEINFO_MIME_TYPE);
        if ($info === false) {
            return 'application/octet-stream';
        }
        return (string) finfo_file($info, $tmpName);
    }

    public function doubleDotExtension(array $extension): string
    {
        $doubleDotArray = array_slice($extension, -2, 2);
        $doubleDot = strtolower((string) preg_replace('/[^a-zA-Z.]/', '', implode('.', $doubleDotArray)));
        if (in_array($doubleDot, $this->connector->CONFIG['DOUBLE_DOTS_EXTENSIONS'] ?? [], true)) {
            return $doubleDot;
        }
        return (string) end($extension);
    }

    public function fileExtension(string $filename): string|bool
    {
        if (!str_contains($filename, '.')) {
            return false;
        }
        $extension = explode('.', strtolower($filename));
        $result = substr_count($filename, '.') === 2
            ? $this->doubleDotExtension($extension)
            : (string) end($extension);
        return preg_match('/\A[a-z0-9]{1,16}\z/', $result) === 1 ? $result : false;
    }

    public function checkMimeBlacklist(): void
    {
        if (in_array($this->FILE_INFO['MIME'], $this->connector->CONFIG['FILTER_MIME'] ?? [], true)) {
            throw new HttpException(415, 'Filetype not allowed');
        }
    }

    public function checkMimeWhitelist(): void
    {
        if (!in_array($this->FILE_INFO['MIME'], $this->connector->CONFIG['FILTER_MIME'] ?? [], true)) {
            throw new HttpException(415, 'Filetype not allowed');
        }
    }

    public function checkExtensionBlacklist(): void
    {
        if (in_array($this->FILE_INFO['EXTENSION'], $this->connector->CONFIG['FILTER_EXTENSIONS'] ?? [], true)) {
            throw new HttpException(415, 'Filetype not allowed');
        }
    }

    public function checkExtensionWhitelist(): void
    {
        if (!in_array($this->FILE_INFO['EXTENSION'], $this->connector->CONFIG['FILTER_EXTENSIONS'] ?? [], true)) {
            throw new HttpException(415, 'Filetype not allowed');
        }
    }

    public function checkNameLength(string $fileName): string
    {
        return strlen($fileName) > 250 ? substr($fileName, 0, 250) : $fileName;
    }

    public function generateName(string $extension): string
    {
        $config = $this->connector->CONFIG;
        $maxRetries = (int) ($config['FILES_RETRIES'] ?? 15);
        $charset = (string) ($config['ID_CHARSET'] ?? 'abcdefghijklmnopqrstuvwxyzABCDEFGHJKLMNOPQRSTUVWXYZ');
        $length = max(4, (int) ($config['NAME_LENGTH'] ?? 10));

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            $name = $this->connector->randomizer->getBytesFromString($charset, $length);
            if ($extension !== '') {
                $name .= '.' . $extension;
            }
            if (!$this->db->dbCheckNameExists($name)) {
                return $name;
            }
        }
        throw new HttpException(500, 'Gave up trying to find an unused name!');
    }

    /**
     * Active content types rejected regardless of extension or filter mode.
     * Uploads are served as opaque downloads, but this blocks dangerous
     * payloads before they ever reach storage.
     */
    private const DANGEROUS_MIMES = [
        'application/x-httpd-php',
        'application/x-php',
        'text/x-php',
        'application/x-sh',
        'text/x-shellscript',
        'application/x-perl',
        'application/x-python-code',
        'application/x-msdownload',
        'application/x-dosexec',
        'application/x-executable',
        'application/x-mach-binary',
        'application/x-msdos-program',
    ];

    public function validate(): void
    {
        $config = $this->connector->CONFIG;
        if ($config['BLACKLIST_DB']) {
            $this->db->checkFileBlacklist($this->FILE_INFO['XXH']);
        }
        if (in_array($this->FILE_INFO['MIME'], self::DANGEROUS_MIMES, true)) {
            throw new HttpException(415, 'Filetype not allowed');
        }
        $filter = $config['FILTER_MODE'];
        $hasExtension = !empty($this->FILE_INFO['EXTENSION']);
        if ($filter) {
            $this->checkMimeBlacklist();
            if ($hasExtension) {
                $this->checkExtensionBlacklist();
            }
        } else {
            $this->checkMimeWhitelist();
            if ($hasExtension) {
                $this->checkExtensionWhitelist();
            }
        }
    }

    public function uploadFile(): array
    {
        $this->validate();
        $config = $this->connector->CONFIG;
        $ttl = isset($config['_upload_expire_ttl'])
            ? (int) $config['_upload_expire_ttl']
            : Config::expireSeconds($config);
        $expiresAt = $this->connector->currentTime + $ttl;

        if (!$this->FILE_INFO['DUPE']) {
            $root = $config['FILES_ROOT'];
            if (!is_dir($root) || !is_writable($root)) {
                throw new HttpException(500, 'File storage path not accessible.');
            }
            $destination = $root . $this->FILE_INFO['FILENAME'];
            if (empty($config['BENCHMARK_MODE'])) {
                if (!$this->moveToStorage($this->FILE_INFO['TEMP_NAME'], $destination)) {
                    throw new HttpException(500, 'Failed to move file to destination.');
                }
                if (!chmod($destination, 0644)) {
                    throw new HttpException(500, 'Failed to change file permissions.');
                }
            }
            $this->db->newIntoDB($this->FILE_INFO, $this->fingerPrintInfo, $expiresAt);
        }

        return [
            'hash' => $this->FILE_INFO['XXH'],
            'filename' => $this->FILE_INFO['FILENAME'],
            'url' => 'https://' . $config['FILE_DOMAIN'] . '/' . $this->FILE_INFO['FILENAME'],
            'size' => (int) $this->FILE_INFO['SIZE'],
            'dupe' => (bool) $this->FILE_INFO['DUPE'],
            'expires_at' => $expiresAt,
        ];
    }

    private function moveToStorage(string $source, string $destination): bool
    {
        if (is_uploaded_file($source) && @move_uploaded_file($source, $destination)) {
            return true;
        }
        if (@rename($source, $destination)) {
            return true;
        }
        if (@copy($source, $destination)) {
            @unlink($source);
            return true;
        }
        return false;
    }
}
