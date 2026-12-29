<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\ExpiryService;

try {
    $config = Config::load();
    $db = new Database($config);
    $result = (new ExpiryService($db, $config))->run();
    echo sprintf(
        "Expired: %d, deleted: %d, chunk dirs removed: %d, failed: %d\n",
        $result['expired'],
        $result['deleted'],
        $result['chunks'],
        count($result['failed'])
    );
    if ($result['failed'] !== []) {
        fwrite(STDERR, 'Failed to remove: ' . implode(', ', $result['failed']) . "\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Expiry run failed: ' . $e->getMessage() . "\n");
    exit(1);
}
