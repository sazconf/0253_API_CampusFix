<?php

declare(strict_types=1);

use App\Database\CategorySeeder;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Logger;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be executed from the command line.\n");
    exit(1);
}

$basePath = dirname(__DIR__, 2);
require $basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

try {
    Env::load($basePath);
    Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

    $logger = new Logger(
        $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log'
    );
    $pdo = Database::getConnection($logger);
    $seeder = new CategorySeeder($pdo);
    $result = $seeder->seed();

    echo sprintf(
        "Complaint categories seeded: inserted=%d, skipped=%d, total=%d\n",
        $result['inserted'],
        $result['skipped'],
        $result['total']
    );
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    Database::disconnect();
}
