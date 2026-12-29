<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

final class EndpointsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__) . '/static/php/healthz.php';
        require_once dirname(__DIR__) . '/static/php/metrics.php';
    }

    public function testHealthzPayloadReflectsDbAndStorageChecks(): void
    {
        self::assertSame(
            ['status' => 'ok', 'db' => true, 'storage' => true, 'version' => '2.2.0'],
            healthzPayload(true, true)
        );
        self::assertSame(
            ['status' => 'degraded', 'db' => true, 'storage' => false, 'version' => '2.2.0'],
            healthzPayload(true, false)
        );
        self::assertSame('degraded', healthzPayload(false, true)['status']);
    }

    public function testMetricsAccessAllowsAdminOrLoopbackOnly(): void
    {
        self::assertTrue(metricsAllowed(true, '203.0.113.9'));
        self::assertTrue(metricsAllowed(false, '127.0.0.1'));
        self::assertTrue(metricsAllowed(false, '::1'));
        self::assertFalse(metricsAllowed(false, '203.0.113.9'));
        self::assertFalse(metricsAllowed(false, 'unknown'));
    }

    public function testMetricsRenderIncludesAllSeries(): void
    {
        $body = metricsRender([
            'files_total' => 2,
            'files_bytes' => 17,
            'ratelimit_entries' => 1,
            'expired_last_run_total' => 3,
        ]);
        self::assertStringContainsString("uguu_files_total 2\n", $body);
        self::assertStringContainsString("uguu_files_bytes 17\n", $body);
        self::assertStringContainsString("uguu_ratelimit_entries 1\n", $body);
        self::assertStringContainsString("uguu_expired_last_run_total 3\n", $body);
        self::assertStringContainsString('uguu_build_info{version="2.2.0"} 1', $body);
    }

    public function testMetricsSnapshotReadsDatabaseAndLastExpiryRun(): void
    {
        $this->insertFile('a.txt', time(), '12345');
        $this->db->DB->exec("INSERT INTO ratelimit (iphash, files, bytes, time) VALUES ('k', 1, 5, " . time() . ')');
        $hasApcu = extension_loaded('apcu') && apcu_enabled();
        if ($hasApcu) {
            apcu_store('uguu_expire_last_run', ['expired' => 4, 'deleted' => 4, 'chunks' => 0, 'ran_at' => time()]);
        }
        try {
            $snapshot = metricsSnapshot($this->db);
            self::assertSame(1, $snapshot['files_total']);
            self::assertSame(5, $snapshot['files_bytes']);
            self::assertSame(1, $snapshot['ratelimit_entries']);
            self::assertSame($hasApcu ? 4 : 0, $snapshot['expired_last_run_total']);
        } finally {
            if ($hasApcu) {
                apcu_delete('uguu_expire_last_run');
            }
        }
    }
}
