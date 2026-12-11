<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * Base class for feature-specific request validators added in later milestones.
 */
abstract class AbstractValidator
{
    /**
     * Define field validation rules using Validator rule syntax.
     *
     * @return array<string, string|array<int, string>>
     */
    abstract protected function rules(): array;

    /**
     * @param array<string, mixed> $data
     */
    public function validate(array $data): ValidationResult
    {
        return Validator::validate($data, $this->rules());
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateOrFail(array $data, string $message = 'Validation failed.'): array
    {
        return Validator::validateOrFail($data, $this->rules(), $message);
    }
}
