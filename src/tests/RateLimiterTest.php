<?php

declare(strict_types=1);

namespace Pomf\Uguu\Tests;

use Pomf\Uguu\Classes\RateLimiter;

final class RateLimiterTest extends TestCase
{
    public function testFileLimitBlocksTheNextRequest(): void
    {
        $limiter = new RateLimiter($this->db);
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($limiter->allow('key1', 1, 100, 5, 60), "request $i");
        }
        self::assertFalse($limiter->allow('key1', 1, 100, 5, 60));
    }

    /**
     * The legacy implementation used === against the limit, so a first
     * request of 6 files stored 6 and never blocked again.
     */
    public function testOversizedFirstRequestDoesNotPermanentlyBypassLimit(): void
    {
        $limiter = new RateLimiter($this->db);
        self::assertTrue($limiter->allow('big', 6, 600, 5, 60));
        self::assertFalse($limiter->allow('big', 1, 100, 5, 60));
        self::assertFalse($limiter->allow('big', 10, 100, 5, 60));
        $stored = (int) $this->db->DB->query("SELECT files FROM ratelimit WHERE iphash = 'big'")->fetchColumn();
        self::assertSame(5, $stored);
    }

    public function testTimeoutResetsWindowButKeepsKey(): void
    {
        $limiter = new RateLimiter($this->db);
        self::assertTrue($limiter->allow('expire', 5, 10, 5, 60));
        self::assertFalse($limiter->allow('expire', 1, 10, 5, 60));
        $this->db->DB->exec("UPDATE ratelimit SET time = " . (time() - 61) . " WHERE iphash = 'expire'");
        self::assertTrue($limiter->allow('expire', 1, 10, 5, 60));
    }

    public function testByteLimitIsEnforced(): void
    {
        $limiter = new RateLimiter($this->db);
        self::assertTrue($limiter->allow('bytes', 1, 400, 5, 60, 500));
        self::assertFalse($limiter->allow('bytes', 1, 200, 5, 60, 500));
        self::assertTrue($limiter->allow('bytes', 1, 50, 5, 60, 500));
    }

    public function testApcuBucketEnforcesCap(): void
    {
        if (!extension_loaded('apcu') || !apcu_enabled()) {
            self::markTestSkipped('APCu CLI is not enabled in this PHP runtime.');
        }
        $bucket = 'test-' . bin2hex(random_bytes(4));
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue(RateLimiter::apcuAllow($bucket, 'ip', 3, 60));
        }
        self::assertFalse(RateLimiter::apcuAllow($bucket, 'ip', 3, 60));
    }
}
