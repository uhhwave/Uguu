<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use PDO;

/**
 * Database access layer.
 *
 * One PDO connection per request, exceptions enabled, and durable SQLite
 * settings (WAL + NORMAL + busy_timeout) applied on every connection — not
 * only in the schema file.
 */
class Database
{
    public PDO $DB;
    public string $dbType;
    public array $CONFIG;

    public function __construct(array $config, ?PDO $pdo = null)
    {
        $this->CONFIG = $config;
        $this->dbType = strtolower((string) ($config['DB_MODE'] ?? 'sqlite'));
        $this->DB = $pdo ?? self::connect($config);
    }

    public static function connect(array $config): PDO
    {
        $mode = strtolower((string) ($config['DB_MODE'] ?? 'sqlite'));
        $path = (string) ($config['DB_PATH'] ?? '');
        $user = $config['DB_USER'] ?? null;
        $pass = $config['DB_PASS'] ?? null;
        if ($user === 'NULL' || $user === '') {
            $user = null;
        }
        if ($pass === 'NULL' || $pass === '') {
            $pass = null;
        }

        $dsn = match ($mode) {
            'sqlite' => 'sqlite:' . $path,
            'mysql' => 'mysql:host=' . ($config['DB_HOST'] ?? 'localhost') .
                ';dbname=' . ($config['DB_NAME'] ?? 'uguu') . ';charset=utf8mb4',
            'pgsql' => 'pgsql:host=' . ($config['DB_HOST'] ?? 'localhost') .
                ';dbname=' . ($config['DB_NAME'] ?? 'uguu'),
            default => throw new HttpException(500, 'Unsupported database mode.'),
        };

        $db = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($mode === 'sqlite') {
            $db->exec('PRAGMA journal_mode = WAL');
            $db->exec('PRAGMA synchronous = NORMAL');
            $db->exec('PRAGMA busy_timeout = 5000');
            $db->exec('PRAGMA foreign_keys = ON');
        }
        return $db;
    }

    public function dbCheckNameExists(string $name): bool
    {
        $stmt = $this->DB->prepare('SELECT 1 FROM files WHERE filename = :name LIMIT 1');
        $stmt->execute([':name' => $name]);
        return $stmt->fetchColumn() !== false;
    }

    public function checkFileBlacklist(string $hash): void
    {
        $stmt = $this->DB->prepare('SELECT 1 FROM blacklist WHERE hash = :hash LIMIT 1');
        $stmt->execute([':hash' => $hash]);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpException(415, 'File blacklisted.');
        }
    }

    /**
     * Anti-dupe lookup. Behaviour deliberately unchanged; callers only use it
     * when ANTI_DUPE is explicitly enabled.
     */
    public function antiDupe(string $hash): array
    {
        $stmt = $this->DB->prepare('SELECT filename FROM files WHERE hash = :hash LIMIT 1');
        $stmt->execute([':hash' => $hash]);
        $filename = $stmt->fetchColumn();
        return is_string($filename) && $filename !== ''
            ? ['result' => true, 'name' => $filename]
            : ['result' => false];
    }

    public function newIntoDB(array $fileInfo, array $fingerPrintInfo, ?int $expiresAt = null): void
    {
        $stmt = $this->DB->prepare(
            'INSERT INTO files (hash, originalname, filename, size, date, ip, expires_at) ' .
            'VALUES (:hash, :orig, :name, :size, :date, :ip, :expires_at)'
        );
        $stmt->execute([
            ':hash' => $fileInfo['XXH'],
            ':orig' => $fileInfo['NAME'],
            ':name' => $fileInfo['FILENAME'],
            ':size' => (int) $fileInfo['SIZE'],
            ':date' => (int) $fingerPrintInfo['timestamp'],
            ':ip' => $fingerPrintInfo['ip'] ?? null,
            ':expires_at' => $expiresAt,
        ]);
    }

    public function deleteFileRow(string $filename): void
    {
        $stmt = $this->DB->prepare('DELETE FROM files WHERE filename = :f');
        $stmt->execute([':f' => $filename]);
    }

    public function compareTime(int $timestamp, int $seconds, ?int $now = null): bool
    {
        return (($now ?? time()) - $timestamp) > $seconds;
    }

    /**
     * Run a callback inside a write transaction.
     *
     * SQLite acquires an IMMEDIATE lock so concurrent writers cannot race
     * between a SELECT and its UPDATE. MySQL/PostgreSQL use row locks.
     */
    public function transaction(callable $callback): mixed
    {
        if ($this->dbType === 'sqlite') {
            $this->DB->exec('BEGIN IMMEDIATE');
        } elseif (!$this->DB->inTransaction()) {
            $this->DB->beginTransaction();
        }
        try {
            $result = $callback($this->DB);
            if ($this->DB->inTransaction()) {
                $this->DB->commit();
            } else {
                $this->DB->exec('COMMIT');
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->DB->inTransaction()) {
                $this->DB->rollBack();
            } else {
                $this->DB->exec('ROLLBACK');
            }
            throw $e;
        }
    }
}
