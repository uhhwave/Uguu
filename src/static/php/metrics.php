<?php

declare(strict_types=1);

/*
 * Prometheus metrics endpoint. Restricted to authenticated admins and
 * loopback so upload counts and rate-limit keys are never exposed publicly.
 */

use Pomf\Uguu\Classes\ClientIp;
use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\SecurityHeaders;

foreach ([__DIR__ . '/../vendor/autoload.php', dirname(__DIR__, 2) . '/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

function metricsAllowed(bool $adminAuthenticated, string $clientIp): bool
{
    return $adminAuthenticated === true || in_array($clientIp, ['127.0.0.1', '::1'], true);
}

function metricsSnapshot(Database $db): array
{
    $row = $db->DB->query('SELECT COUNT(*) AS total, COALESCE(SUM(size), 0) AS bytes FROM files')
        ->fetch(\PDO::FETCH_ASSOC);
    $ratelimit = $db->DB->query('SELECT COUNT(*) FROM ratelimit')->fetchColumn();
    $lastRun = (extension_loaded('apcu') && apcu_enabled())
        ? apcu_fetch('uguu_expire_last_run', $ok)
        : false;
    return [
        'files_total' => (int) ($row['total'] ?? 0),
        'files_bytes' => (int) ($row['bytes'] ?? 0),
        'ratelimit_entries' => (int) $ratelimit,
        'expired_last_run_total' => ($ok ?? false) && is_array($lastRun)
            ? (int) ($lastRun['expired'] ?? 0)
            : 0,
    ];
}

function metricsRender(array $snapshot, string $version = '2.2.0'): string
{
    return implode("\n", [
        '# HELP uguu_files_total Number of stored file rows.',
        '# TYPE uguu_files_total gauge',
        'uguu_files_total ' . (int) ($snapshot['files_total'] ?? 0),
        '# HELP uguu_files_bytes Total size of stored files in bytes.',
        '# TYPE uguu_files_bytes gauge',
        'uguu_files_bytes ' . (int) ($snapshot['files_bytes'] ?? 0),
        '# HELP uguu_ratelimit_entries Number of rate-limit rows.',
        '# TYPE uguu_ratelimit_entries gauge',
        'uguu_ratelimit_entries ' . (int) ($snapshot['ratelimit_entries'] ?? 0),
        '# HELP uguu_expired_last_run_total Files expired during the last expiry run.',
        '# TYPE uguu_expired_last_run_total gauge',
        'uguu_expired_last_run_total ' . (int) ($snapshot['expired_last_run_total'] ?? 0),
        '# HELP uguu_build_info Build information.',
        '# TYPE uguu_build_info gauge',
        'uguu_build_info{version="' . str_replace(['"', "\n", '\\'], '', $version) . '"} 1',
        '',
    ]);
}

if (PHP_SAPI !== 'cli') {
    if (session_status() === PHP_SESSION_NONE && isset($_COOKIE['uguu_admin'])) {
        session_name('uguu_admin');
        @session_start();
    }
    $adminAuthenticated = ($_SESSION['uguu_admin_authenticated'] ?? false) === true;
    if (!metricsAllowed($adminAuthenticated, ClientIp::trusted())) {
        SecurityHeaders::apply('api');
        http_response_code(403);
        echo "Forbidden\n";
        exit;
    }

    SecurityHeaders::apply('api');
    header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
    try {
        $snapshot = metricsSnapshot(new Database(Config::load()));
    } catch (Throwable) {
        $snapshot = [
            'files_total' => 0,
            'files_bytes' => 0,
            'ratelimit_entries' => 0,
            'expired_last_run_total' => 0,
        ];
    }
    http_response_code(200);
    echo metricsRender($snapshot);
}
