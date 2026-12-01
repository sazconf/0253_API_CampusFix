<?php

declare(strict_types=1);

namespace App\Utils;

use RuntimeException;

/**
 * Centralized dot-notation configuration store.
 */
final class Config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    /**
     * Load configuration array from the given PHP file path.
     */
    public static function load(string $configPath): void
    {
        if (!is_file($configPath)) {
            throw new RuntimeException("Configuration file not found: {$configPath}");
        }

        $loaded = require $configPath;
        if (!is_array($loaded)) {
            throw new RuntimeException("Configuration file must return an array: {$configPath}");
        }

        self::$items = $loaded;
    }

    /**
     * Retrieve a configuration value using dot-notation (e.g. "app.api_prefix").
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return self::$items;
        }

        $segments = explode('.', $key);
        $current = self::$items;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * Return the full loaded configuration array.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return self::$items;
    }

    /**
     * Reset configuration state (primarily for isolated tests).
     */
    public static function reset(): void
    {
        self::$items = [];
    }
}
