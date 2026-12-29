<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\Migrations;
use Pomf\Uguu\Classes\RateLimiter;

final class SchemaTest extends TestCase
{
    /** Fresh installs using the SQL reference schema must work with the runtime. */
    public function testReferenceSqliteSchemaMatchesRuntimeQueries(): void
    {
        $ref = dirname(__DIR__) . '/static/dbSchemas/sqlite_schema.sql';
        $pdo = new \PDO('sqlite:' . $this->config['DB_PATH'], null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec((string) file_get_contents($ref));

        // Re-create the Database wrapper on the already-initialised file.
        $this->db = new Database($this->config);
        self::assertSame([], Migrations::run($this->db));

        $limiter = new RateLimiter($this->db);
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($limiter->allow('fresh-install', 1, 10, 5, 60, 100));
        }
        self::assertFalse($limiter->allow('fresh-install', 1, 10, 5, 60, 100));
    }

    public function testSchemaV3IsIdempotentAndPresentInAllReferenceSchemas(): void
    {
        $columns = $this->db->DB->query("PRAGMA table_info('files')")->fetchAll(\PDO::FETCH_ASSOC);
        $names = array_map(static fn (array $column): string => strtolower((string) $column['name']), $columns);
        self::assertContains('expires_at', $names);
        self::assertSame([], Migrations::run($this->db));
        self::assertSame(4, (int) $this->db->DB->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn());

        foreach (['sqlite', 'mysql', 'postgres'] as $dialect) {
            $sql = (string) file_get_contents(dirname(__DIR__) . '/static/dbSchemas/' . $dialect . '_schema.sql');
            self::assertMatchesRegularExpression('/`?expires_at`?\s+BIGINT/i', $sql, $dialect . ' schema');
        }
    }

    public function testSchemaV3UpgradesLegacyFilesTableWithoutLosingRows(): void
    {
        $legacyPath = $this->tmpDir . '/legacy.sq3';
        $pdo = new \PDO('sqlite:' . $legacyPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec(
            'CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, hash VARCHAR(64), ' .
            'originalname VARCHAR(255), filename VARCHAR(255) NOT NULL UNIQUE, ' .
            'size INTEGER, date INTEGER, ip VARCHAR(45))'
        );
        $pdo->exec("INSERT INTO files (hash, originalname, filename, size, date, ip) VALUES ('h', 'old.txt', 'old.txt', 3, 1000, NULL)");
        $pdo->exec('CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY, applied INTEGER NOT NULL)');
        $pdo->exec('INSERT INTO schema_migrations (version, applied) VALUES (1, 1), (2, 1)');

        $legacyDb = new Database(array_merge($this->config, ['DB_PATH' => $legacyPath]));
        self::assertSame(['3_per_file_expiry', '4_legacy_columns'], Migrations::run($legacyDb));
        self::assertSame([], Migrations::run($legacyDb));
        $row = $legacyDb->DB->query("SELECT date, expires_at FROM files WHERE filename = 'old.txt'")
            ->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(1000, (int) $row['date']);
        self::assertNull($row['expires_at']);
    }

    public function testSchemaV4AddsMissingLegacyColumnsWithoutLosingRows(): void
    {
        $legacyPath = $this->tmpDir . '/legacy-columns.sq3';
        $pdo = new \PDO('sqlite:' . $legacyPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec(
            'CREATE TABLE ratelimit (id INTEGER PRIMARY KEY AUTOINCREMENT, iphash CHAR(40), ' .
            'time INTEGER, files INTEGER)'
        );
        $pdo->exec(
            'CREATE TABLE blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, hash CHAR(40), ' .
            'originalname VARCHAR(255), time INTEGER)'
        );
        $pdo->exec("INSERT INTO ratelimit (iphash, time, files) VALUES ('old-ip', 1000, 2)");
        $pdo->exec('CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY, applied INTEGER NOT NULL)');
        $pdo->exec('INSERT INTO schema_migrations (version, applied) VALUES (1, 1), (2, 1), (3, 1)');

        $legacyDb = new Database(array_merge($this->config, ['DB_PATH' => $legacyPath]));
        self::assertSame(['4_legacy_columns'], Migrations::run($legacyDb));
        self::assertSame([], Migrations::run($legacyDb));

        $rateColumns = array_map(
            static fn (array $c): string => strtolower((string) $c['name']),
            $legacyDb->DB->query("PRAGMA table_info('ratelimit')")->fetchAll(\PDO::FETCH_ASSOC)
        );
        self::assertContains('bytes', $rateColumns);
        $blacklistColumns = array_map(
            static fn (array $c): string => strtolower((string) $c['name']),
            $legacyDb->DB->query("PRAGMA table_info('blacklist')")->fetchAll(\PDO::FETCH_ASSOC)
        );
        self::assertContains('ip', $blacklistColumns);
        $row = $legacyDb->DB->query("SELECT files FROM ratelimit WHERE iphash = 'old-ip'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(2, (int) $row['files']);
    }
}
