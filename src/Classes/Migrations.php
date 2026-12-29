<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use PDO;

/**
 * Idempotent schema migrations with a version table.
 *
 * Replaces runtime CREATE TABLE IF NOT EXISTS calls scattered across endpoints
 * and brings all three supported dialects to the same schema.
 */
final class Migrations
{
    private const VERSIONS = [
        1 => 'base',
        2 => 'wavee',
        3 => 'per_file_expiry',
        4 => 'legacy_columns',
    ];

    public static function run(Database $db): array
    {
        $pdo = $db->DB;
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (' .
            'version INTEGER PRIMARY KEY, applied INTEGER NOT NULL)'
        );
        $applied = [];
        $stmt = $pdo->query('SELECT version FROM schema_migrations');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $version) {
            $applied[(int) $version] = true;
        }

        $result = [];
        foreach (self::VERSIONS as $version => $name) {
            if (isset($applied[$version])) {
                continue;
            }
            $pdo->beginTransaction();
            try {
                foreach (self::statements($db, $name) as $sql) {
                    $pdo->exec($sql);
                }
                $insert = $pdo->prepare('INSERT INTO schema_migrations (version, applied) VALUES (:v, :t)');
                $insert->execute([':v' => $version, ':t' => time()]);
                $pdo->commit();
                $result[] = $version . '_' . $name;
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        return $result;
    }

    private static function statements(Database $db, string $name): array
    {
        $dialect = $db->dbType;
        $pdo = $db->DB;
        $auto = match ($dialect) {
            'mysql' => 'INT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'SERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $int = $dialect === 'mysql' ? 'BIGINT' : 'INTEGER';
        $indexIfNotExists = $dialect === 'mysql' ? 'CREATE INDEX' : 'CREATE INDEX IF NOT EXISTS';

        if ($name === 'per_file_expiry') {
            if (self::hasColumn($pdo, $dialect, 'files', 'expires_at')) {
                return [];
            }
            $alter = match ($dialect) {
                'mysql' => 'ALTER TABLE files ADD COLUMN expires_at BIGINT DEFAULT NULL',
                'pgsql' => 'ALTER TABLE files ADD COLUMN expires_at BIGINT NULL',
                default => 'ALTER TABLE files ADD COLUMN expires_at BIGINT',
            };
            return [$alter];
        }

        if ($name === 'legacy_columns') {
            $sql = [];
            if (self::hasTable($pdo, $dialect, 'ratelimit') && !self::hasColumn($pdo, $dialect, 'ratelimit', 'bytes')) {
                $sql[] = "ALTER TABLE ratelimit ADD COLUMN bytes {$int} NOT NULL DEFAULT 0";
            }
            if (self::hasTable($pdo, $dialect, 'blacklist') && !self::hasColumn($pdo, $dialect, 'blacklist', 'ip')) {
                $sql[] = 'ALTER TABLE blacklist ADD COLUMN ip VARCHAR(45)';
            }
            return $sql;
        }

        if ($name === 'base') {
            return [
                "CREATE TABLE IF NOT EXISTS files (
                    id {$auto}, hash VARCHAR(64), originalname VARCHAR(255),
                    filename VARCHAR(255) NOT NULL UNIQUE, size {$int}, date {$int}, ip VARCHAR(45)
                )",
                "CREATE TABLE IF NOT EXISTS blacklist (
                    id {$auto}, hash VARCHAR(64), originalname VARCHAR(255),
                    time {$int}, ip VARCHAR(45)
                )",
                "CREATE TABLE IF NOT EXISTS ratelimit (
                    id {$auto}, iphash VARCHAR(64) NOT NULL UNIQUE,
                    time {$int}, files {$int}, bytes {$int} NOT NULL DEFAULT 0
                )",
                "{$indexIfNotExists} files_hash_idx ON files (hash)",
                "{$indexIfNotExists} blacklist_hash_idx ON blacklist (hash)",
                "{$indexIfNotExists} ratelimit_time_idx ON ratelimit (time)",
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS uguu_deletes (
                token VARCHAR(64) PRIMARY KEY, filename VARCHAR(255) NOT NULL, created INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS uguu_admin_uploads (
                filename VARCHAR(255) PRIMARY KEY, uploaded_at INTEGER NOT NULL, size INTEGER NOT NULL,
                original_name VARCHAR(255), client_mime VARCHAR(127)
            )',
            'CREATE TABLE IF NOT EXISTS uguu_admin_removals (
                filename VARCHAR(255) PRIMARY KEY, reason TEXT NOT NULL, removed_at INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS uguu_permanent (
                slug VARCHAR(160) PRIMARY KEY, filename VARCHAR(255) NOT NULL,
                original_name VARCHAR(255) NOT NULL DEFAULT \'\', mime VARCHAR(127) NOT NULL DEFAULT \'\',
                size INTEGER NOT NULL DEFAULT 0, uploaded INTEGER NOT NULL DEFAULT 0,
                updated INTEGER NOT NULL DEFAULT 0
            )',
            "{$indexIfNotExists} uguu_deletes_filename_idx ON uguu_deletes (filename)",
            "{$indexIfNotExists} uguu_admin_removals_time_idx ON uguu_admin_removals (removed_at)",
        ];
    }

    private static function hasTable(PDO $pdo, string $dialect, string $table): bool
    {
        if ($dialect === 'mysql') {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() ' .
                'AND table_name = :table LIMIT 1'
            );
            $stmt->execute([':table' => $table]);
            return $stmt->fetchColumn() !== false;
        }
        if ($dialect === 'pgsql') {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_name = :table LIMIT 1'
            );
            $stmt->execute([':table' => $table]);
            return $stmt->fetchColumn() !== false;
        }
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :table LIMIT 1");
        $stmt->execute([':table' => $table]);
        return $stmt->fetchColumn() !== false;
    }

    private static function hasColumn(PDO $pdo, string $dialect, string $table, string $column): bool
    {
        if ($dialect === 'mysql') {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() ' .
                'AND table_name = :table AND column_name = :column LIMIT 1'
            );
            $stmt->execute([':table' => $table, ':column' => $column]);
            return $stmt->fetchColumn() !== false;
        }
        if ($dialect === 'pgsql') {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.columns WHERE table_name = :table ' .
                'AND column_name = :column LIMIT 1'
            );
            $stmt->execute([':table' => $table, ':column' => $column]);
            return $stmt->fetchColumn() !== false;
        }
        foreach ($pdo->query("PRAGMA table_info('{$table}')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (strtolower((string) ($row['name'] ?? '')) === $column) {
                return true;
            }
        }
        return false;
    }
}
