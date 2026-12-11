<?php

declare(strict_types=1);

namespace App\Validators;

use InvalidArgumentException;

/**
 * Reusable declarative request payload validator producing structured field errors.
 */
final class Validator
{
    private const SIMPLE_RULES = [
        'required',
        'optional',
        'nullable',
        'string',
        'integer',
        'int',
        'boolean',
        'bool',
        'email',
        'confirmed',
    ];

    /**
     * Validate $data against $rules without throwing an exception.
     *
     * @param array<string, mixed> $data
     * @param array<string, string|array<int, string>> $rules
     */
    public static function validate(array $data, array $rules): ValidationResult
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $rawSpec) {
            $parsedRules = self::parseRules($rawSpec);
            $hasRule = static fn (string $name): bool => in_array($name, array_column($parsedRules, 'name'), true);

            $isRequired = $hasRule('required');
            $isNullable = $hasRule('nullable');
            $isIntegerField = $hasRule('integer') || $hasRule('int');

            if (!array_key_exists($field, $data)) {
                if ($isRequired) {
                    $errors[$field][] = "The {$field} field is required.";
                }
                continue;
            }

            $value = $data[$field];

            if ($value === null) {
                if ($isNullable) {
                    $validated[$field] = null;
                    continue;
                }

                $errors[$field][] = $isRequired
                    ? "The {$field} field is required."
                    : "The {$field} field must not be null.";
                continue;
            }

            if ($isRequired && ((is_string($value) && trim($value) === '') || $value === [])) {
                $errors[$field][] = "The {$field} field is required.";
                continue;
            }

            $fieldErrors = [];
            foreach ($parsedRules as $rule) {
                $error = self::evaluateRule($field, $value, $data, $rule['name'], $rule['param'], $isIntegerField);
                if ($error !== null) {
                    $fieldErrors[] = $error;
                }
            }

            if ($fieldErrors !== []) {
                $errors[$field] = $fieldErrors;
            } else {
                $validated[$field] = $value;
            }
        }

        return new ValidationResult($errors, $validated);
    }

    /**
     * Validate $data and throw HttpException (422) if any rule fails.
     *
     * @param array<string, mixed> $data
     * @param array<string, string|array<int, string>> $rules
     * @return array<string, mixed>
     */
    public static function validateOrFail(array $data, array $rules, string $message = 'Validation failed.'): array
    {
        return self::validate($data, $rules)->throwIfFailed($message);
    }

    /**
     * @param string|array<int, string> $rawSpec
     * @return array<int, array{name: string, param: ?string}>
     */
    private static function parseRules(string|array $rawSpec): array
    {
        $tokens = is_string($rawSpec)
            ? explode('|', $rawSpec)
            : $rawSpec;

        $parsed = [];
        foreach ($tokens as $token) {
            $trimmed = trim((string) $token);
            if ($trimmed === '') {
                continue;
            }

            $colonPos = strpos($trimmed, ':');
            if ($colonPos === false) {
                $name = strtolower($trimmed);
                if (!in_array($name, self::SIMPLE_RULES, true)) {
                    throw new InvalidArgumentException("Unsupported validation rule: {$trimmed}");
                }
                $parsed[] = ['name' => $name, 'param' => null];
                continue;
            }

            $name = strtolower(substr($trimmed, 0, $colonPos));
            $param = substr($trimmed, $colonPos + 1);
            if (!in_array($name, ['min', 'max', 'in'], true) || $param === '') {
                throw new InvalidArgumentException("Invalid parameterized validation rule: {$trimmed}");
            }

            if (in_array($name, ['min', 'max'], true) && filter_var($param, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException("Validation rule {$name} requires an integer parameter: {$trimmed}");
            }

            $parsed[] = ['name' => $name, 'param' => $param];
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $allData
     */
    private static function evaluateRule(
        string $field,
        mixed $value,
        array $allData,
        string $ruleName,
        ?string $param,
        bool $isIntegerField
    ): ?string {
        return match ($ruleName) {
            'required', 'optional', 'nullable' => null,
            'string' => is_string($value) ? null : "The {$field} field must be a string.",
            'integer', 'int' => self::isStrictInteger($value)
                ? null
                : "The {$field} field must be an integer.",
            'boolean', 'bool' => is_bool($value)
                ? null
                : "The {$field} field must be a boolean.",
            'email' => (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false)
                ? null
                : "The {$field} field must be a valid email address.",
            'min' => self::checkMin($field, $value, (int) $param, $isIntegerField),
            'max' => self::checkMax($field, $value, (int) $param, $isIntegerField),
            'in' => self::checkIn($field, $value, (string) $param),
            'confirmed' => (array_key_exists($field . '_confirmation', $allData) && $allData[$field . '_confirmation'] === $value)
                ? null
                : "The {$field} confirmation does not match.",
            default => throw new InvalidArgumentException("Unsupported validation rule: {$ruleName}"),
        };
    }

    private static function isStrictInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        if (is_string($value)) {
            return preg_match('/^-?\d+$/', $value) === 1;
        }

        return false;
    }

    private static function checkMin(string $field, mixed $value, int $min, bool $isIntegerField): ?string
    {
        if ($isIntegerField) {
            if (!self::isStrictInteger($value)) {
                return null;
            }
            return ((int) $value) < $min
                ? "The {$field} field must be at least {$min}."
                : null;
        }

        if (!is_string($value)) {
            return null;
        }

        return mb_strlen($value) < $min
            ? "The {$field} field must be at least {$min} characters."
            : null;
    }

    private static function checkMax(string $field, mixed $value, int $max, bool $isIntegerField): ?string
    {
        if ($isIntegerField) {
            if (!self::isStrictInteger($value)) {
                return null;
            }
            return ((int) $value) > $max
                ? "The {$field} field must not exceed {$max}."
                : null;
        }

        if (!is_string($value)) {
            return null;
        }

        return mb_strlen($value) > $max
            ? "The {$field} field must not exceed {$max} characters."
            : null;
    }

    private static function checkIn(string $field, mixed $value, string $param): ?string
    {
        $allowed = array_values(array_filter(
            array_map('trim', explode(',', $param)),
            static fn (string $item): bool => $item !== ''
        ));

        if (!is_string($value) && !is_int($value)) {
            return sprintf('The %s field must be one of: %s.', $field, implode(', ', $allowed));
        }

        if (!in_array((string) $value, $allowed, true)) {
            return sprintf('The %s field must be one of: %s.', $field, implode(', ', $allowed));
        }

        return null;
    }
}
