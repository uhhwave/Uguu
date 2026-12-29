<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\ClientIp;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\HttpException;
use Pomf\Uguu\Classes\Migrations;

final class CoreTest extends TestCase
{
    public function testExpirySecondsSupportsAllUnits(): void
    {
        self::assertSame(120, Config::expireSeconds(['expireTime' => 2, 'expireTimeUnit' => 'minutes']));
        self::assertSame(86400, Config::expireSeconds(['expireTime' => 1, 'expireTimeUnit' => 'days']));
        self::assertSame(604800, Config::expireSeconds(['expireTime' => 1, 'expireTimeUnit' => 'weeks']));
        self::assertSame(99 * 86400, Config::expireSeconds(['expireTime' => 99, 'expireTimeUnit' => 'BOGUS']));
    }

    public function testEnvOverridesAreAppliedAndNormalised(): void
    {
        putenv('UGUU_MAX_UPLOAD_SIZE=42');
        putenv('UGUU_LOG_IP=true');
        putenv('UGUU_DB_USER=NULL');
        try {
            $config = Config::load($this->configPath, true);
            self::assertSame(42, $config['max_upload_size']);
            self::assertTrue($config['LOG_IP']);
            self::assertNull($config['DB_USER']);
            self::assertSame($this->filesRoot, $config['FILES_ROOT']);
        } finally {
            putenv('UGUU_MAX_UPLOAD_SIZE');
            putenv('UGUU_LOG_IP');
            putenv('UGUU_DB_USER');
        }
    }

    public function testMigrationsAreIdempotentAndCreateDurabilityPragmas(): void
    {
        self::assertSame([], Migrations::run($this->db));
        $tables = $this->db->DB->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['files', 'blacklist', 'ratelimit', 'uguu_deletes', 'uguu_admin_uploads',
                  'uguu_admin_removals', 'uguu_permanent', 'schema_migrations'] as $table) {
            self::assertContains($table, $tables);
        }
        self::assertNotContains('accounts', $tables);
        self::assertSame('wal', strtolower((string) $this->db->DB->query('PRAGMA journal_mode')->fetchColumn()));
        self::assertSame(1, (int) $this->db->DB->query('PRAGMA synchronous')->fetchColumn());
        self::assertSame('VARCHAR(45)', (string) $this->db->DB->query("SELECT type FROM pragma_table_info('files') WHERE name='ip'")->fetchColumn());
    }

    public function testFilenameIsUniqueInSchema(): void
    {
        $this->insertFile('dup.txt', time());
        $this->expectException(\PDOException::class);
        $this->insertFile('dup.txt', time());
    }

    public function testClientIpIgnoresForwardedHeaders(): void
    {
        self::assertSame(
            '203.0.113.9',
            ClientIp::trusted([
                'REMOTE_ADDR' => '203.0.113.9',
                'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
                'HTTP_X_REAL_IP' => '5.6.7.8',
            ])
        );
        self::assertSame('unknown', ClientIp::trusted(['HTTP_CF_CONNECTING_IP' => '1.2.3.4']));
        self::assertNotSame(ClientIp::key('1.2.3.4'), ClientIp::key('1.2.3.5'));
    }

    public function testUnsupportedDatabaseModeThrows(): void
    {
        $this->expectException(HttpException::class);
        new Database(['DB_MODE' => 'oracle', 'DB_PATH' => ':memory:']);
    }

    public function testParseExpiryValidDurationsAndCap(): void
    {
        $config = ['expireTime' => 1, 'expireTimeUnit' => 'days'];
        self::assertSame(30, Config::parseExpiry('30s', $config));
        self::assertSame(1800, Config::parseExpiry('30m', $config));
        self::assertSame(3600, Config::parseExpiry('1h', $config));
        self::assertSame(86400, Config::parseExpiry('1d', $config));
        self::assertSame(86400, Config::parseExpiry('1w', $config));
        self::assertSame(86400, Config::parseExpiry('999999999999999999999d', $config));
    }

    public function testParseExpiryRejectsZeroAndUnknownFormats(): void
    {
        foreach (['0s', '0d', '', '10y', '1M', '1.5h', '-1h', '1', 'abc'] as $input) {
            try {
                Config::parseExpiry($input, ['expireTime' => 14, 'expireTimeUnit' => 'days']);
                self::fail("Expected 400 for '{$input}'");
            } catch (HttpException $e) {
                self::assertSame(400, $e->status);
                self::assertSame('Invalid expiry duration.', $e->getMessage());
            }
        }
    }

    public function testEffectiveExpiryHonoursPerFileExpiryAndLegacyDefault(): void
    {
        $config = ['expireTime' => 14, 'expireTimeUnit' => 'days'];
        $now = 1700000000;
        self::assertSame(
            $now + 3600,
            Config::effectiveExpiry(['date' => $now - 86400, 'expires_at' => $now + 3600], $config)
        );
        self::assertSame(
            $now + 14 * 86400,
            Config::effectiveExpiry(['date' => $now, 'expires_at' => null], $config)
        );
        self::assertSame($now + 14 * 86400, Config::effectiveExpiry(['date' => $now], $config));
        self::assertSame(0, Config::effectiveExpiry(['date' => 'bad-date'], $config));
    }
}
