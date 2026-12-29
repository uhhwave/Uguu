<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * Trusted client IP resolution.
 *
 * nginx's real_ip module replaces REMOTE_ADDR using only the proxy ranges in
 * set_real_ip_from; forwarded headers from arbitrary clients are never trusted
 * here. All rate-limit keys and chunk ownership hashes use a keyed HMAC so a
 * small IPv4 space cannot be brute-forced from the stored digests.
 */
final class ClientIp
{
    public static function trusted(?array $server = null): string
    {
        $server ??= $_SERVER;
        $ip = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
    }

    public static function key(string $ip, array $config = []): string
    {
        return hash_hmac('sha256', $ip, self::secret($config));
    }

    public static function secret(array $config = []): string
    {
        $env = getenv('UGUU_IP_HASH_SECRET');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        // Derive a stable per-installation secret from values that are never
        // public (DB path + admin password). Falls back to a fixed label only
        // when neither is configured, e.g. in a bare unit test.
        $material = (string) ($config['DB_PATH'] ?? '') . '|' . (string) getenv('UGUU_ADMIN_PASSWORD');
        return hash('sha256', 'uguu/ip-key/' . $material, true);
    }

    public static function userAgent(?array $server = null): string
    {
        $server ??= $_SERVER;
        $ua = $server['HTTP_USER_AGENT'] ?? '';
        return substr(is_string($ua) ? $ua : '', 0, 255);
    }
}
