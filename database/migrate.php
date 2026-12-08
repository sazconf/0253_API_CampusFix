<?php

declare(strict_types=1);

use App\Database\MigrationRunner;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Logger;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be executed from the command line.\n");
    exit(1);
}

$basePath = dirname(__DIR__);
require $basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$command = strtolower((string) ($argv[1] ?? 'up'));

try {
    Env::load($basePath);
    Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

    $logger = new Logger(
        $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log'
    );
    $pdo = Database::getConnection($logger);
    $runner = new MigrationRunner($pdo, $basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');

    if ($command === 'status') {
        $rows = $runner->status();
        echo "CampusFix Migration Status\n";
        echo str_repeat('-', 72) . "\n";
        if ($rows === []) {
            echo "No migration files found.\n";
            exit(0);
        }

        foreach ($rows as $row) {
            $statusLabel = strtoupper($row['status']);
            $batchInfo = $row['batch'] !== null ? sprintf('batch %d (%s)', $row['batch'], (string) $row['executed_at']) : '-';
            echo sprintf("[%-8s] %-46s %s\n", $statusLabel, $row['migration'], $batchInfo);
        }
        exit(0);
    }

    if ($command === 'up' || $command === 'run' || $command === 'migrate') {
        $result = $runner->migrate();
        if ($result['executed'] === []) {
            echo sprintf("Nothing to migrate (%d already executed).\n", count($result['skipped']));
            exit(0);
        }

        echo sprintf("Executed %d migration(s) in batch %d:\n", count($result['executed']), (int) $result['batch']);
        foreach ($result['executed'] as $migration) {
            echo "  + {$migration}\n";
        }
        if ($result['skipped'] !== []) {
            echo sprintf("Skipped %d already-executed migration(s).\n", count($result['skipped']));
        }
        exit(0);
    }

    fwrite(STDERR, "Unknown command '{$command}'. Usage: php database/migrate.php [up|status]\n");
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    Database::disconnect();
}
