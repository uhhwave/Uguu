<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use PDO;

/**
 * Complete lifecycle cleanup for expired uploads.
 *
 * Deletes the stored file before its database row so an unlink failure keeps
 * the row for the next run rather than leaking an orphan file. Also removes
 * dependent delete tokens, upload metadata, stale rate-limit rows and
 * abandoned chunk staging directories.
 */
final class ExpiryService
{
    public function __construct(
        private readonly Database $db,
        private readonly array $CONFIG,
    ) {
    }

    public function collect(?int $now = null): array
    {
        $now ??= time();
        $stmt = $this->db->DB->prepare(
            'SELECT id, filename FROM files ' .
            'WHERE COALESCE(expires_at, date + :defaultSeconds) <= :now'
        );
        // PDO_SQLite binds execute() integers as TEXT; without PARAM_INT an
        // INTEGER expression compared to a TEXT parameter is always less than it.
        $stmt->bindValue(':defaultSeconds', Config::expireSeconds($this->CONFIG), PDO::PARAM_INT);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();
        $ids = [];
        $filenames = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = (int) $row['id'];
            $filenames[] = (string) $row['filename'];
        }
        return ['ids' => $ids, 'filenames' => $filenames];
    }

    /**
     * @return array{expired:int, deleted:int, failed:list<string>, chunks:int}
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $expired = $this->collect($now);
        $root = rtrim((string) ($this->CONFIG['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
        $deleted = [];
        $failed = [];

        foreach ($expired['filenames'] as $filename) {
            if (!DeleteToken::validFilename($filename)) {
                continue;
            }
            $path = $root . $filename;
            clearstatcache(true, $path);
            if (!is_file($path) || @unlink($path)) {
                $deleted[] = $filename;
            } else {
                $failed[] = $filename;
            }
        }

        if ($deleted !== []) {
            $this->db->transaction(function (PDO $pdo) use ($deleted, $now): void {
                $placeholders = implode(',', array_fill(0, count($deleted), '?'));
                $stmt = $pdo->prepare("DELETE FROM files WHERE filename IN ({$placeholders})");
                $stmt->execute($deleted);

                foreach (['uguu_deletes', 'uguu_admin_uploads'] as $table) {
                    if ($this->tableExists($pdo, $table)) {
                        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE filename IN ({$placeholders})");
                        $stmt->execute($deleted);
                    }
                }
            });
        }

        // Stale rate-limit rows are purged on every run, including runs with
        // no expired files, so the table cannot grow without bound.
        $ratelimitCutoff = $now - max(86400, (int) ($this->CONFIG['RATE_LIMIT_TIMEOUT'] ?? 60) * 4);
        $stmt = $this->db->DB->prepare('DELETE FROM ratelimit WHERE time < :cutoff');
        $stmt->execute([':cutoff' => $ratelimitCutoff]);

        // Removal notices are shown on old links but must not grow forever.
        if ($this->tableExists($this->db->DB, 'uguu_admin_removals')) {
            $stmt = $this->db->DB->prepare('DELETE FROM uguu_admin_removals WHERE removed_at < :cutoff');
            $stmt->execute([':cutoff' => $now - max(86400, Config::expireSeconds($this->CONFIG))]);
        }

        $chunks = (new ChunkUpload($this->CONFIG, 'internal'))->gc();
        $stats = [
            'expired' => count($expired['filenames']),
            'deleted' => count($deleted),
            'failed' => $failed,
            'chunks' => $chunks,
        ];
        if (extension_loaded('apcu') && apcu_enabled()) {
            apcu_store('uguu_expire_last_run', [
                'expired' => $stats['expired'],
                'deleted' => $stats['deleted'],
                'chunks' => $stats['chunks'],
                'ran_at' => $now,
            ]);
        }
        return $stats;
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        try {
            $pdo->query("SELECT 1 FROM {$table} LIMIT 1")->fetchColumn();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
