<?php

declare(strict_types=1);

namespace App\Validators;

use App\Utils\HttpException;

/**
 * Immutable outcome of running validation rules against input data.
 */
final class ValidationResult
{
    /** @var array<string, string[]> */
    private array $errors;

    /** @var array<string, mixed> */
    private array $validated;

    /**
     * @param array<string, string[]> $errors
     * @param array<string, mixed> $validated
     */
    public function __construct(array $errors, array $validated)
    {
        $this->errors = $errors;
        $this->validated = $validated;
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function fails(): bool
    {
        return !$this->isValid();
    }

    /**
     * @return array<string, string[]>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        return $this->validated;
    }

    /**
     * Return validated values or throw a 422 Unprocessable Entity HttpException.
     *
     * @return array<string, mixed>
     */
    public function throwIfFailed(string $message = 'Validation failed.'): array
    {
        if ($this->fails()) {
            throw HttpException::unprocessableEntity($message, $this->errors);
        }

        return $this->validated;
    }
}
