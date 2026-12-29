<?php

declare(strict_types=1);

/*
 * Liveness/readiness endpoint for containers and load balancers.
 */

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\SecurityHeaders;

foreach ([__DIR__ . '/../vendor/autoload.php', dirname(__DIR__, 2) . '/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

function healthzPayload(bool $db, bool $storage, string $version = '2.2.0'): array
{
    return [
        'status' => ($db && $storage) ? 'ok' : 'degraded',
        'db' => $db,
        'storage' => $storage,
        'version' => $version,
    ];
}

if (PHP_SAPI !== 'cli') {
    SecurityHeaders::apply('api');
    header('Content-Type: application/json; charset=UTF-8');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['status' => 'method_not_allowed', 'version' => '2.2.0']);
        exit;
    }

    $dbOk = false;
    $storageOk = false;
    try {
        $config = Config::load();
        $storageRoot = rtrim((string) ($config['FILES_ROOT'] ?? ''), '/');
        $storageOk = $storageRoot !== '' && is_dir($storageRoot) && is_writable($storageRoot);
        (new Database($config))->DB->query('SELECT 1')->fetchColumn();
        $dbOk = true;
    } catch (Throwable) {
        // Reported as degraded below.
    }

    $payload = healthzPayload($dbOk, $storageOk);
    http_response_code($payload['status'] === 'ok' ? 200 : 503);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
}
