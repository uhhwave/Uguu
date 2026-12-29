<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\DeleteToken;
use Pomf\Uguu\Classes\ExpiryService;

final class ExpiryServiceTest extends TestCase
{
    public function testExpiredUploadsAndDependentRowsAreRemoved(): void
    {
        $old = time() - 15 * 86400;
        $this->insertFile('old.txt', $old, 'old data');
        $this->insertFile('fresh.txt', time(), 'fresh data');
        $tokens = new DeleteToken($this->db);
        $token = $tokens->issue('old.txt');
        $other = $tokens->issue('fresh.txt');
        $this->db->DB->exec("INSERT INTO uguu_admin_uploads (filename, uploaded_at, size) VALUES ('old.txt', {$old}, 8)");
        $this->db->DB->exec("INSERT INTO uguu_admin_uploads (filename, uploaded_at, size) VALUES ('fresh.txt', " . time() . ', 10)');
        $this->db->DB->exec("INSERT INTO ratelimit (iphash, files, bytes, time) VALUES ('stale', 1, 10, " . ($old - 86400) . ')');

        $result = (new ExpiryService($this->db, $this->config))->run();
        self::assertSame(1, $result['expired']);
        self::assertSame(1, $result['deleted']);
        self::assertSame([], $result['failed']);
        self::assertFileDoesNotExist($this->filesRoot . 'old.txt');
        self::assertFileExists($this->filesRoot . 'fresh.txt');
        self::assertNull($tokens->filenameFor($token));
        self::assertSame('fresh.txt', $tokens->filenameFor($other));
        self::assertSame(1, (int) $this->db->DB->query('SELECT COUNT(*) FROM files')->fetchColumn());
        self::assertSame(1, (int) $this->db->DB->query('SELECT COUNT(*) FROM uguu_admin_uploads')->fetchColumn());
        self::assertSame(0, (int) $this->db->DB->query("SELECT COUNT(*) FROM ratelimit WHERE iphash='stale'")->fetchColumn());
    }

    public function testUnlinkFailureKeepsDatabaseRowForRetry(): void
    {
        $old = time() - 15 * 86400;
        $this->insertFile('locked.txt', $old);
        chmod($this->filesRoot, 0550);
        try {
            $result = (new ExpiryService($this->db, $this->config))->run();
            self::assertSame(['locked.txt'], $result['failed']);
            self::assertSame(1, (int) $this->db->DB->query('SELECT COUNT(*) FROM files')->fetchColumn());
        } finally {
            chmod($this->filesRoot, 0750);
        }
    }

    public function testCollectUsesBoundCutoff(): void
    {
        $this->insertFile('expired.txt', time() - 15 * 86400);
        $this->insertFile('active.txt', time());
        $ids = (new ExpiryService($this->db, $this->config))->collect();
        self::assertSame(['expired.txt'], $ids['filenames']);
        self::assertCount(1, $ids['ids']);
    }

    public function testCustomPerFileExpiryOverridesDefaultAndRecordsStats(): void
    {
        $now = time();
        $this->insertFile('short.txt', $now - 10, 'short');
        $this->insertFile('long.txt', $now - 15 * 86400, 'long');
        $this->db->DB->prepare('UPDATE files SET expires_at = :e WHERE filename = :f')
            ->execute([':e' => $now - 60, ':f' => 'short.txt']);
        $this->db->DB->prepare('UPDATE files SET expires_at = :e WHERE filename = :f')
            ->execute([':e' => $now + 3600, ':f' => 'long.txt']);

        $result = (new ExpiryService($this->db, $this->config))->run();
        self::assertSame(1, $result['expired']);
        self::assertSame(1, $result['deleted']);
        self::assertFileDoesNotExist($this->filesRoot . 'short.txt');
        self::assertFileExists($this->filesRoot . 'long.txt');
        $stmt = $this->db->DB->prepare('SELECT expires_at FROM files WHERE filename = :f');
        $stmt->execute([':f' => 'long.txt']);
        self::assertSame($now + 3600, (int) $stmt->fetchColumn());

        if (extension_loaded('apcu') && apcu_enabled()) {
            $last = apcu_fetch('uguu_expire_last_run', $ok);
            self::assertTrue($ok);
            self::assertSame(1, $last['expired']);
            self::assertSame(1, $last['deleted']);
            self::assertSame(['expired', 'deleted', 'chunks', 'ran_at'], array_keys($last));
            self::assertGreaterThan(0, $last['ran_at']);
            apcu_delete('uguu_expire_last_run');
        }
    }

    public function testRunPurgesStaleRatelimitEvenWhenNoFilesExpired(): void
    {
        $now = time();
        $this->insertFile('active.txt', $now);
        $this->db->DB->exec("INSERT INTO ratelimit (iphash, files, bytes, time) VALUES ('stale', 1, 10, " . ($now - 90000) . ')');
        $this->db->DB->exec("INSERT INTO ratelimit (iphash, files, bytes, time) VALUES ('recent', 1, 10, {$now})");

        $result = (new ExpiryService($this->db, $this->config))->run();
        self::assertSame(0, $result['expired']);
        self::assertSame(0, $result['deleted']);
        self::assertSame(0, (int) $this->db->DB->query("SELECT COUNT(*) FROM ratelimit WHERE iphash = 'stale'")->fetchColumn());
        self::assertSame(1, (int) $this->db->DB->query("SELECT COUNT(*) FROM ratelimit WHERE iphash = 'recent'")->fetchColumn());
    }
}
