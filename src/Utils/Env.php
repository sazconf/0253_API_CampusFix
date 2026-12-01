<?php

declare(strict_types=1);

namespace App\Utils;

use Dotenv\Dotenv;
use RuntimeException;

/**
 * Loads and validates environment variables from .env using vlucas/phpdotenv.
 */
final class Env
{
    private const REQUIRED_KEYS = [
        'APP_NAME',
        'APP_ENV',
        'APP_URL',
        'API_PREFIX',
        'DB_HOST',
        'DB_PORT',
        'DB_DATABASE',
        'DB_USERNAME',
        'AUTH_TOKEN_SECRET',
        'AUTH_TOKEN_TTL_SECONDS',
        'UPLOAD_MAX_SIZE_BYTES',
        'UPLOAD_ALLOWED_MIME_TYPES',
        'UPLOAD_BASE_PATH',
    ];

    private const ALLOWED_ENVIRONMENTS = [
        'local',
        'development',
        'staging',
        'production',
        'testing',
    ];

    private const POSITIVE_INT_KEYS = [
        'DB_PORT',
        'AUTH_TOKEN_TTL_SECONDS',
        'UPLOAD_MAX_SIZE_BYTES',
    ];

    /**
     * Load environment variables from $basePath/.env and validate required settings.
     */
    public static function load(string $basePath, bool $override = false): void
    {
        $dotenv = $override
            ? Dotenv::createMutable($basePath)
            : Dotenv::createImmutable($basePath);

        $dotenv->safeLoad();
        self::validate();
    }

    /**
     * Validate presence and format of required environment variables.
     */
    public static function validate(): void
    {
        $errors = [];

        foreach (self::REQUIRED_KEYS as $key) {
            $value = self::get($key);
            if ($value === null || trim($value) === '') {
                $errors[] = "Missing or empty required environment variable: {$key}";
            }
        }

        $env = self::get('APP_ENV');
        if ($env !== null && trim($env) !== '' && !in_array(strtolower(trim($env)), self::ALLOWED_ENVIRONMENTS, true)) {
            $errors[] = sprintf(
                'Invalid APP_ENV "%s". Expected one of: %s',
                $env,
                implode(', ', self::ALLOWED_ENVIRONMENTS)
            );
        }

        foreach (self::POSITIVE_INT_KEYS as $key) {
            $raw = self::get($key);
            if ($raw !== null && trim($raw) !== '') {
                $parsed = filter_var(trim($raw), FILTER_VALIDATE_INT);
                if ($parsed === false || $parsed <= 0) {
                    $errors[] = "Environment variable {$key} must be a positive integer.";
                }
            }
        }

        if ($errors !== []) {
            throw new RuntimeException(
                "Environment configuration validation failed:\n- " . implode("\n- ", $errors)
            );
        }
    }

    /**
     * Retrieve a string environment variable or fallback default.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }

        if (array_key_exists($key, $_SERVER)) {
            return (string) $_SERVER[$key];
        }

        $value = getenv($key);
        if ($value !== false) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * Retrieve a boolean environment variable.
     */
    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null || trim($value) === '') {
            return $default;
        }

        $normalized = strtolower(trim($value));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }

    /**
     * Retrieve an integer environment variable.
     */
    public static function getInt(string $key, int $default = 0): int
    {
        $value = self::get($key);
        if ($value === null || trim($value) === '') {
            return $default;
        }

        $parsed = filter_var(trim($value), FILTER_VALIDATE_INT);
        return $parsed === false ? $default : $parsed;
    }

    /**
     * Retrieve a comma-separated environment variable as a trimmed list.
     *
     * @param string[] $default
     * @return string[]
     */
    public static function getArray(string $key, array $default = []): array
    {
        $value = self::get($key);
        if ($value === null || trim($value) === '') {
            return $default;
        }

        $items = array_map('trim', explode(',', $value));
        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }
}
