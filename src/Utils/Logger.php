<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Lightweight structured file logger writing to storage/logs/app.log.
 */
final class Logger
{
    private string $logFilePath;

    public function __construct(string $logFilePath)
    {
        $this->logFilePath = $logFilePath;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context = []): void
    {
        $dir = dirname($this->logFilePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $contextJson = $context !== []
            ? ' ' . (json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}')
            : '';

        $line = sprintf("[%s] [%s] %s%s%s", gmdate('c'), $level, $message, $contextJson, PHP_EOL);
        @file_put_contents($this->logFilePath, $line, FILE_APPEND | LOCK_EX);
    }
}
