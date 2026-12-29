<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * Single source of truth for Uguu configuration.
 *
 * Environment variables (UGUU_*) override config.json so the same image can
 * be deployed to different environments without rebuilding templates. APCu
 * caches the result with a short TTL; reload() invalidates it immediately.
 */
final class Config
{
    private const CACHE_PREFIX = 'uguu_config_v2_';
    private const CACHE_TTL = 300;

    private const ENV_MAP = [
        'DEBUG' => 'UGUU_DEBUG',
        'BENCHMARK_MODE' => 'UGUU_BENCHMARK_MODE',
        'max_upload_size' => 'UGUU_MAX_UPLOAD_SIZE',
        'expireTime' => 'UGUU_EXPIRE_TIME',
        'expireTimeUnit' => 'UGUU_EXPIRE_TIME_UNIT',
        'permanent_max_mb' => 'UGUU_PERMANENT_MAX_MB',
        'siteName' => 'UGUU_SITE_NAME',
        'DOMAIN' => 'UGUU_DOMAIN',
        'FILE_DOMAIN' => 'UGUU_FILE_DOMAIN',
        'abuseContact' => 'UGUU_ABUSE_CONTACT',
        'infoContact' => 'UGUU_INFO_CONTACT',
        'DB_MODE' => 'UGUU_DB_MODE',
        'DB_PATH' => 'UGUU_DB_PATH',
        'DB_USER' => 'UGUU_DB_USER',
        'DB_PASS' => 'UGUU_DB_PASS',
        'LOG_IP' => 'UGUU_LOG_IP',
        'ANTI_DUPE' => 'UGUU_ANTI_DUPE',
        'BLACKLIST_DB' => 'UGUU_BLACKLIST_DB',
        'FILTER_MODE' => 'UGUU_FILTER_MODE',
        'RATE_LIMIT' => 'UGUU_RATE_LIMIT',
        'RATE_LIMIT_TIMEOUT' => 'UGUU_RATE_LIMIT_TIMEOUT',
        'RATE_LIMIT_FILES' => 'UGUU_RATE_LIMIT_FILES',
        'RATE_LIMIT_BYTES_MB' => 'UGUU_RATE_LIMIT_BYTES_MB',
        'FILES_ROOT' => 'UGUU_FILES_ROOT',
    ];

    public static function path(?string $configFile = null): string
    {
        return $configFile ?? (__DIR__ . '/../config.json');
    }

    public static function load(?string $configFile = null, bool $fresh = false): array
    {
        $path = self::path($configFile);
        $apcu = extension_loaded('apcu') && apcu_enabled();
        $key = self::CACHE_PREFIX . substr(hash('sha256', $path), 0, 16);

        if (!$fresh && $apcu) {
            $cached = apcu_fetch($key, $ok);
            if ($ok && is_array($cached) && ($cached['mtime'] ?? null) === @filemtime($path)) {
                return $cached['config'];
            }
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new HttpException(500, 'Cannot read settings file.');
        }
        $config = json_decode($raw, true);
        if (!is_array($config)) {
            throw new HttpException(500, 'Invalid JSON in config file.');
        }
        $config = self::applyEnv($config);
        $config = self::normalise($config);

        if ($apcu) {
            apcu_store($key, ['mtime' => @filemtime($path), 'config' => $config], self::CACHE_TTL);
        }
        return $config;
    }

    public static function reload(?string $configFile = null): array
    {
        if (extension_loaded('apcu') && apcu_enabled()) {
            $key = self::CACHE_PREFIX . substr(hash('sha256', self::path($configFile)), 0, 16);
            apcu_delete($key);
        }
        return self::load($configFile, true);
    }

    private static function applyEnv(array $config): array
    {
        foreach (self::ENV_MAP as $setting => $env) {
            $value = getenv($env);
            if ($value === false || $value === '') {
                continue;
            }
            $current = $config[$setting] ?? null;
            if (is_bool($current)) {
                $config[$setting] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($current)) {
                $config[$setting] = (int) $value;
            } else {
                $config[$setting] = $value;
            }
        }
        return $config;
    }

    private static function normalise(array $config): array
    {
        foreach (['DB_USER', 'DB_PASS'] as $key) {
            if (!isset($config[$key]) || strtolower((string) $config[$key]) === 'null') {
                $config[$key] = null;
            }
        }
        $config['FILES_ROOT'] = rtrim((string) ($config['FILES_ROOT'] ?? '/var/www/files/'), '/') . '/';
        $config['max_upload_size'] = max(1, (int) ($config['max_upload_size'] ?? 200));
        $config['expireTime'] = max(1, (int) ($config['expireTime'] ?? 14));
        $config['RATE_LIMIT_TIMEOUT'] = max(1, (int) ($config['RATE_LIMIT_TIMEOUT'] ?? 60));
        $config['RATE_LIMIT_FILES'] = max(1, (int) ($config['RATE_LIMIT_FILES'] ?? 5));
        return $config;
    }

    public static function expireSeconds(array $config): int
    {
        $multipliers = [
            'SECONDS' => 1,
            'MINUTES' => 60,
            'HOURS' => 3600,
            'DAYS' => 86400,
            'WEEKS' => 604800,
            'MONTHS' => 2592000,
            'YEARS' => 31536000,
        ];
        $unit = strtoupper((string) ($config['expireTimeUnit'] ?? 'DAYS'));
        return max(1, (int) ($config['expireTime'] ?? 14)) * ($multipliers[$unit] ?? 86400);
    }

    /**
     * Parse a client-supplied TTL (e.g. 30m, 1h, 7d) into seconds, clamped to
     * the installation's maximum expiry.
     */
    public static function parseExpiry(string $input, array $config): int
    {
        $cap = self::expireSeconds($config);
        $input = trim($input);
        $units = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

        if (preg_match('/^([0-9]+)([smhdw])$/', $input, $matches) !== 1 ||
            ltrim($matches[1], '0') === '') {
            throw new HttpException(400, 'Invalid expiry duration.');
        }

        $multiplier = $units[$matches[2]];
        if (strlen($matches[1]) > 18 || (int) $matches[1] > intdiv($cap, $multiplier)) {
            return $cap;
        }
        return (int) $matches[1] * $multiplier;
    }

    /**
     * Absolute expiry timestamp for a file row, honouring its per-file TTL
     * and falling back to the configured default for legacy rows.
     *
     * @param array<string, mixed> $row
     */
    public static function effectiveExpiry(array $row, array $config): int
    {
        if (isset($row['expires_at']) && $row['expires_at'] !== null && $row['expires_at'] !== '') {
            return (int) $row['expires_at'];
        }
        $dateValue = $row['date'] ?? null;
        $uploadedAt = is_numeric($dateValue) ? (int) $dateValue : strtotime((string) $dateValue);
        if ($uploadedAt === false) {
            return 0;
        }
        if ($uploadedAt > 100000000000) {
            $uploadedAt = (int) floor($uploadedAt / 1000);
        }
        return $uploadedAt + self::expireSeconds($config);
    }
}
