<?php

declare(strict_types=1);

namespace App\Utils;

use RuntimeException;
use Throwable;

/**
 * Represents an HTTP-aware exception mapped cleanly to JSON error responses.
 */
final class HttpException extends RuntimeException
{
    /** @var array<int|string, mixed> */
    private array $errors;

    private int $statusCode;

    /**
     * @param array<int|string, mixed> $errors
     */
    public function __construct(
        string $message,
        int $statusCode = 400,
        array $errors = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->errors = $errors;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function badRequest(string $message = 'Bad request.', array $errors = []): self
    {
        return new self($message, 400, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function unauthorized(string $message = 'Authentication required.', array $errors = []): self
    {
        return new self($message, 401, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function forbidden(string $message = 'Forbidden.', array $errors = []): self
    {
        return new self($message, 403, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function notFound(string $message = 'Resource not found.', array $errors = []): self
    {
        return new self($message, 404, $errors);
    }

    /**
     * @param string[] $allowedMethods
     */
    public static function methodNotAllowed(string $message = 'Method not allowed.', array $allowedMethods = []): self
    {
        $errors = $allowedMethods !== [] ? ['allowed_methods' => array_values($allowedMethods)] : [];
        return new self($message, 405, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function conflict(string $message = 'Conflict.', array $errors = []): self
    {
        return new self($message, 409, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function unprocessableEntity(string $message = 'Validation failed.', array $errors = []): self
    {
        return new self($message, 422, $errors);
    }

    /**
     * @param array<int|string, mixed> $errors
     */
    public static function internalServerError(string $message = 'Internal server error.', array $errors = []): self
    {
        return new self($message, 500, $errors);
    }
}
