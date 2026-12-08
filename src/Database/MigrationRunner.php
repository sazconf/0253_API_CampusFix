<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Deterministic SQL migration runner backed by the schema_migrations tracking table.
 */
final class MigrationRunner
{
    private const TRACKING_TABLE = 'schema_migrations';

    private PDO $pdo;
    private string $migrationsDir;

    public function __construct(PDO $pdo, string $migrationsDir)
    {
        $this->pdo = $pdo;
        $this->migrationsDir = rtrim($migrationsDir, '/\\');
    }

    /**
     * Create the schema_migrations tracking table if it does not yet exist.
     */
    public function ensureTrackingTable(): void
    {
        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS %s (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                migration VARCHAR(255) NOT NULL,
                batch INT UNSIGNED NOT NULL,
                executed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_schema_migrations_migration (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            self::TRACKING_TABLE
        );

        $this->pdo->exec($sql);
    }

    /**
     * Return sorted migration filenames (*.sql) in deterministic order.
     *
     * @return string[]
     */
    public function getMigrationFiles(): array
    {
        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException("Migrations directory not found: {$this->migrationsDir}");
        }

        $entries = scandir($this->migrationsDir);
        if ($entries === false) {
            throw new RuntimeException("Unable to read migrations directory: {$this->migrationsDir}");
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = $this->migrationsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($fullPath) && strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'sql') {
                $files[] = $entry;
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Return executed migrations keyed by migration filename.
     *
     * @return array<string, array{batch: int, executed_at: string}>
     */
    public function getExecutedMigrations(): array
    {
        $this->ensureTrackingTable();

        $stmt = $this->pdo->query(
            sprintf(
                'SELECT migration, batch, executed_at FROM %s ORDER BY id ASC',
                self::TRACKING_TABLE
            )
        );

        $executed = [];
        if ($stmt !== false) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $name = (string) $row['migration'];
                $executed[$name] = [
                    'batch' => (int) $row['batch'],
                    'executed_at' => (string) $row['executed_at'],
                ];
            }
        }

        return $executed;
    }

    /**
     * Return execution status for every discovered SQL migration file.
     *
     * @return array<int, array{migration: string, status: string, batch: ?int, executed_at: ?string}>
     */
    public function status(): array
    {
        $files = $this->getMigrationFiles();
        $executed = $this->getExecutedMigrations();

        $rows = [];
        foreach ($files as $file) {
            if (isset($executed[$file])) {
                $rows[] = [
                    'migration' => $file,
                    'status' => 'executed',
                    'batch' => $executed[$file]['batch'],
                    'executed_at' => $executed[$file]['executed_at'],
                ];
            } else {
                $rows[] = [
                    'migration' => $file,
                    'status' => 'pending',
                    'batch' => null,
                    'executed_at' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Execute all pending migrations in deterministic order without re-running applied ones.
     *
     * @return array{executed: string[], skipped: string[], batch: ?int}
     */
    public function migrate(): array
    {
        $this->ensureTrackingTable();

        $files = $this->getMigrationFiles();
        $alreadyExecuted = $this->getExecutedMigrations();

        $executedNow = [];
        $skipped = [];
        $batch = null;

        $pending = [];
        foreach ($files as $file) {
            if (isset($alreadyExecuted[$file])) {
                $skipped[] = $file;
            } else {
                $pending[] = $file;
            }
        }

        if ($pending === []) {
            return [
                'executed' => [],
                'skipped' => $skipped,
                'batch' => null,
            ];
        }

        $batchStmt = $this->pdo->query(sprintf('SELECT COALESCE(MAX(batch), 0) FROM %s', self::TRACKING_TABLE));
        $maxBatch = $batchStmt !== false ? (int) $batchStmt->fetchColumn() : 0;
        $batch = $maxBatch + 1;

        $recordStmt = $this->pdo->prepare(
            sprintf('INSERT INTO %s (migration, batch) VALUES (:migration, :batch)', self::TRACKING_TABLE)
        );

        foreach ($pending as $file) {
            $path = $this->migrationsDir . DIRECTORY_SEPARATOR . $file;
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException("Failed to read migration file [{$file}].");
            }

            $trimmedSql = trim($sql);
            if ($trimmedSql === '') {
                throw new RuntimeException("Migration file [{$file}] is empty.");
            }

            try {
                // MySQL/MariaDB DDL triggers implicit commits; record tracking row only after DDL succeeds.
                $this->pdo->exec($trimmedSql);
                $recordStmt->execute([
                    'migration' => $file,
                    'batch' => $batch,
                ]);
                $executedNow[] = $file;
            } catch (PDOException $exception) {
                throw new RuntimeException(
                    sprintf('Migration failed [%s]: %s', $file, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }

        return [
            'executed' => $executedNow,
            'skipped' => $skipped,
            'batch' => $batch,
        ];
    }
}
