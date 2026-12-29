<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use PDO;

/**
 * Atomic rate limiting for uploads and short-lived APCu counters.
 *
 * The upload limiter stores both file count and byte count under a unique
 * iphash. Every check + increment happens inside one serialized write
 * transaction and caps the stored count at the limit, so concurrent requests
 * and oversized first requests cannot bypass the limit.
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return bool true when the request is allowed, false when rate limited
     */
    public function allow(string $key, int $files, int $bytes, int $fileLimit, int $timeout, ?int $byteLimit = null): bool
    {
        $now = time();
        $cutoff = $now - $timeout;

        return (bool) $this->db->transaction(function (PDO $pdo) use (
            $key,
            $files,
            $bytes,
            $fileLimit,
            $cutoff,
            $now,
            $byteLimit
        ): bool {
            $this->ensureRow($pdo, $key, $now);
            $stmt = $pdo->prepare('SELECT files, bytes, time FROM ratelimit WHERE iphash = :k LIMIT 1');
            $stmt->execute([':k' => $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $expired = !is_array($row) || (int) $row['time'] <= $cutoff;
            $priorFiles = $expired ? 0 : (int) $row['files'];
            $priorBytes = $expired ? 0 : (int) ($row['bytes'] ?? 0);

            $allowed = $priorFiles < $fileLimit &&
                ($byteLimit === null || $priorBytes + $bytes <= $byteLimit);

            if ($allowed) {
                $newFiles = $expired ? min($files, $fileLimit) : min($priorFiles + $files, $fileLimit);
                $update = $pdo->prepare(
                    'UPDATE ratelimit SET files = :files, bytes = :bytes, time = :time WHERE iphash = :k'
                );
                $update->execute([
                    ':files' => $newFiles,
                    ':bytes' => $priorBytes + $bytes,
                    ':time' => $expired ? $now : (int) $row['time'],
                    ':k' => $key,
                ]);
            }
            return $allowed;
        });
    }

    private function ensureRow(PDO $pdo, string $key, int $now): void
    {
        $sql = match ($this->db->dbType) {
            'pgsql' => 'INSERT INTO ratelimit (iphash, files, bytes, time) VALUES (:k, 0, 0, :t) ON CONFLICT (iphash) DO NOTHING',
            'mysql' => 'INSERT IGNORE INTO ratelimit (iphash, files, bytes, time) VALUES (:k, 0, 0, :t)',
            default => 'INSERT OR IGNORE INTO ratelimit (iphash, files, bytes, time) VALUES (:k, 0, 0, :t)',
        };
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':k' => $key, ':t' => $now]);
    }

    /**
     * APCu token bucket used by chunk, delete and admin login limiters.
     *
     * Uses apcu_add + apcu_inc so concurrent requests cannot race past the cap.
     */
    public static function apcuAllow(string $bucket, string $key, int $max, int $ttl = 60): bool
    {
        if (!extension_loaded('apcu') || !apcu_enabled()) {
            return true;
        }
        $fullKey = 'uguu:' . $bucket . ':' . substr(hash('sha256', $key), 0, 24);
        if (!apcu_exists($fullKey)) {
            if (apcu_add($fullKey, 1, $ttl)) {
                return $max >= 1;
            }
        }
        $count = apcu_inc($fullKey, 1, $success, $ttl);
        return $success && $count !== false && $count <= $max;
    }
}
