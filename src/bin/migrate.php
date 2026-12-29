<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Pomf\Uguu\Classes\Config;
use Pomf\Uguu\Classes\Database;
use Pomf\Uguu\Classes\Migrations;

try {
    $config = Config::load();
    $db = new Database($config);
    $applied = Migrations::run($db);
    echo $applied === [] ? "Schema up to date.\n" : 'Applied: ' . implode(', ', $applied) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
