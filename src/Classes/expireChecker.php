<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * Backwards-compatible wrapper for Uguu's legacy expiry entrypoint.
 */
class expireChecker
{
    public Database $DB;
    public array $CONFIG;
    private ExpiryService $service;

    public function __construct(?array $config = null, ?Database $db = null)
    {
        $this->CONFIG = $config ?? Config::load();
        $this->DB = $db ?? new Database($this->CONFIG);
        $this->service = new ExpiryService($this->DB, $this->CONFIG);
    }

    public function checkDB(): array
    {
        return $this->service->collect();
    }

    public function cleanRateLimitDB(): void
    {
        $stmt = $this->DB->DB->prepare('DELETE FROM ratelimit WHERE time < :cutoff');
        $stmt->execute([':cutoff' => time() - 86400]);
    }

    public function deleteFiles(array $filenames): void
    {
        $root = rtrim((string) ($this->CONFIG['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
        foreach ($filenames as $filename) {
            if (!DeleteToken::validFilename((string) $filename)) {
                continue;
            }
            $path = $root . $filename;
            clearstatcache(true, $path);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function deleteFromDB(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->DB->DB->prepare("DELETE FROM files WHERE id IN ({$placeholders})");
        $stmt->execute(array_map('intval', $ids));
    }

    public function run(): array
    {
        return $this->service->run();
    }
}
