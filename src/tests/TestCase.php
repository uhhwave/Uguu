<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\Migrations;

abstract class TestCase extends BaseTestCase
{
    protected string $tmpDir;
    protected string $filesRoot;
    protected string $configPath;
    protected array $config;
    protected Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/uguu-test-' . bin2hex(random_bytes(6));
        $this->filesRoot = $this->tmpDir . '/files/';
        mkdir($this->filesRoot, 0750, true);
        mkdir($this->tmpDir . '/tmp/', 0750, true);

        $base = Config::load(null, true);
        $this->config = array_merge($base, [
            'dest' => 'dist',
            'DEBUG' => false,
            'BENCHMARK_MODE' => false,
            'DB_MODE' => 'sqlite',
            'DB_PATH' => $this->tmpDir . '/uguu.sq3',
            'DB_USER' => null,
            'DB_PASS' => null,
            'FILES_ROOT' => $this->filesRoot,
            'DOMAIN' => 'uguu.test',
            'FILE_DOMAIN' => 'uguu.test/files',
            'ANTI_DUPE' => false,
            'BLACKLIST_DB' => false,
            'FILTER_MODE' => true,
            'LOG_IP' => false,
            'RATE_LIMIT' => true,
            'RATE_LIMIT_TIMEOUT' => 60,
            'RATE_LIMIT_FILES' => 5,
            'RATE_LIMIT_BYTES_MB' => 100,
            'max_upload_size' => 200,
            'expireTime' => 14,
            'expireTimeUnit' => 'days',
            'FILES_RETRIES' => 15,
            'NAME_LENGTH' => 10,
            'ID_CHARSET' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHJKLMNOPQRSTUVWXYZ',
            'DOUBLE_DOTS_EXTENSIONS' => ['tar.gz'],
            'FILTER_EXTENSIONS' => ['php', 'html', 'svg'],
            'FILTER_MIME' => [],
        ]);
        $this->configPath = $this->tmpDir . '/config.json';
        file_put_contents($this->configPath, json_encode($this->config));

        // Config::load() reads the canonical path unless overridden; tests use
        // a per-test config via direct injection into core services.
        $this->db = new Database($this->config);
        Migrations::run($this->db);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    protected function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0750);
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                @chmod($path, 0640);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    protected function makeUpload(string $content, string $name = 'hello.txt', string $mime = 'text/plain'): array
    {
        $tmp = $this->tmpDir . '/tmp/' . bin2hex(random_bytes(8));
        file_put_contents($tmp, $content);
        return [
            'name' => [$name],
            'type' => [$mime],
            'tmp_name' => [$tmp],
            'error' => [UPLOAD_ERR_OK],
            'size' => [strlen($content)],
        ];
    }

    protected function insertFile(string $filename, int $date, string $content = 'data'): void
    {
        $path = $this->filesRoot . $filename;
        file_put_contents($path, $content);
        $stmt = $this->db->DB->prepare(
            'INSERT INTO files (hash, originalname, filename, size, date, ip) VALUES (:h, :o, :f, :s, :d, NULL)'
        );
        $stmt->execute([
            ':h' => hash('xxh3', $content),
            ':o' => $filename,
            ':f' => $filename,
            ':s' => strlen($content),
            ':d' => $date,
        ]);
    }
}
