<?php

declare(strict_types=1);

namespace App\Utils;

use ErrorException;
use Throwable;

/**
 * Centralized PHP error/exception/shutdown handler producing consistent JSON responses.
 */
final class ErrorHandler
{
    /**
     * Register global error, uncaught exception, and fatal shutdown handlers.
     */
    public static function register(bool $debug = false, ?Logger $logger = null): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(static function (Throwable $exception) use ($debug, $logger): void {
            self::handleException($exception, $debug, $logger)->send();
        });

        register_shutdown_function(static function () use ($debug, $logger): void {
            $error = error_get_last();
            if ($error === null) {
                return;
            }

            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (!in_array($error['type'], $fatalTypes, true)) {
                return;
            }

            $exception = new ErrorException(
                $error['message'],
                0,
                $error['type'],
                $error['file'],
                $error['line']
            );

            self::handleException($exception, $debug, $logger)->send();
        });
    }

    /**
     * Convert any Throwable into a standardized JSON error Response.
     */
    public static function handleException(
        Throwable $exception,
        bool $debug = false,
        ?Logger $logger = null
    ): Response {
        if ($exception instanceof HttpException) {
            return Response::error(
                $exception->getMessage(),
                $exception->getStatusCode(),
                $exception->getErrors()
            );
        }

        $logger?->error($exception->getMessage(), [
            'exception' => $exception::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        $errors = $debug
            ? [
                'exception' => $exception::class,
                'detail' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]
            : [];

        return Response::error('Internal server error.', 500, $errors);
    }
}
