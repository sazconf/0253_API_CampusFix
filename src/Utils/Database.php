<?php

declare(strict_types=1);

namespace App\Utils;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Reusable PDO MySQL connection manager and transaction helper.
 */
final class Database
{
    private static ?PDO $connection = null;

    /**
     * Return the shared PDO connection configured from Config::get('database').
     */
    public static function getConnection(?Logger $logger = null): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $dbConfig = Config::get('database', []);
        if (!is_array($dbConfig)) {
            throw new RuntimeException('Database configuration is invalid or not loaded.');
        }

        self::$connection = self::createConnection($dbConfig, $logger);

        return self::$connection;
    }

    /**
     * Create and configure a new PDO MySQL connection from the supplied config array.
     *
     * @param array<string, mixed> $dbConfig
     */
    public static function createConnection(array $dbConfig, ?Logger $logger = null): PDO
    {
        $host = trim((string) ($dbConfig['host'] ?? ''));
        if ($host === '') {
            throw new RuntimeException('Invalid database configuration: host must not be empty.');
        }

        $portRaw = $dbConfig['port'] ?? 3306;
        $port = is_int($portRaw) ? $portRaw : filter_var((string) $portRaw, FILTER_VALIDATE_INT);
        if ($port === false || $port <= 0 || $port > 65535) {
            throw new RuntimeException('Invalid database configuration: port must be a valid integer between 1 and 65535.');
        }

        $database = trim((string) ($dbConfig['database'] ?? ''));
        if ($database === '') {
            throw new RuntimeException('Invalid database configuration: database name must not be empty.');
        }

        $username = trim((string) ($dbConfig['username'] ?? ''));
        if ($username === '') {
            throw new RuntimeException('Invalid database configuration: username must not be empty.');
        }

        $rawPassword = $dbConfig['password'] ?? '';
        if ($rawPassword !== null && !is_string($rawPassword)) {
            throw new RuntimeException('Invalid database configuration: password must be a string.');
        }
        $password = (string) ($rawPassword ?? '');

        $charset = trim((string) ($dbConfig['charset'] ?? 'utf8mb4'));
        if ($charset === '' || preg_match('/^[a-zA-Z0-9_]+$/', $charset) !== 1) {
            throw new RuntimeException('Invalid database configuration: charset contains invalid characters.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            return new PDO($dsn, $username, $password, $options);
        } catch (PDOException $exception) {
            if ($logger instanceof Logger) {
                $logger->error('Database connection failed', [
                    'host' => $host,
                    'port' => $port,
                    'database' => $database,
                    'code' => (string) $exception->getCode(),
                ]);
            }

            // Never expose credentials, username, or DSN in thrown exception messages.
            throw new RuntimeException('Database connection failed.');
        }
    }

    /**
     * Override the shared PDO instance (primarily for isolated testing).
     */
    public static function setConnection(?PDO $pdo): void
    {
        self::$connection = $pdo;
    }

    /**
     * Close and clear the shared PDO connection.
     */
    public static function disconnect(): void
    {
        self::$connection = null;
    }

    /**
     * Begin a database transaction on the provided or shared PDO connection.
     */
    public static function beginTransaction(?PDO $pdo = null): bool
    {
        return self::resolveConnection($pdo)->beginTransaction();
    }

    /**
     * Commit the active database transaction.
     */
    public static function commit(?PDO $pdo = null): bool
    {
        return self::resolveConnection($pdo)->commit();
    }

    /**
     * Roll back the active database transaction.
     */
    public static function rollBack(?PDO $pdo = null): bool
    {
        return self::resolveConnection($pdo)->rollBack();
    }

    /**
     * Check whether a database transaction is currently active.
     */
    public static function inTransaction(?PDO $pdo = null): bool
    {
        return self::resolveConnection($pdo)->inTransaction();
    }

    /**
     * Execute a callback inside a database transaction with automatic commit/rollback.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback, ?PDO $pdo = null): mixed
    {
        $conn = self::resolveConnection($pdo);
        $startedHere = !$conn->inTransaction();

        if ($startedHere) {
            $conn->beginTransaction();
        }

        try {
            $result = $callback($conn);

            if ($startedHere) {
                $conn->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($startedHere && $conn->inTransaction()) {
                $conn->rollBack();
            }

            throw $exception;
        }
    }

    private static function resolveConnection(?PDO $pdo): PDO
    {
        return $pdo ?? self::getConnection();
    }
}
