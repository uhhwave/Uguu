<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\ExpiryService;

$config = Config::load();
$service = new ExpiryService(new Database($config), $config);
$result = $service->run();

echo sprintf(
    "Expired: %d, deleted: %d, chunk dirs removed: %d, failed: %d\n",
    $result['expired'],
    $result['deleted'],
    $result['chunks'],
    count($result['failed'])
);
if ($result['failed'] !== []) {
    echo 'Failed to remove: ' . implode(', ', $result['failed']) . "\n";
    exit(1);
}
