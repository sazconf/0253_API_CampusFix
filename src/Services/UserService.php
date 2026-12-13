<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuthTokenModel;
use App\Models\UserModel;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Validators\Validator;
use PDO;
use PDOException;

/**
 * Business logic and RBAC/transaction rules for Admin management of REPORTER and TECHNICIAN accounts.
 */
final class UserService
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    private const DISALLOWED_CREATE_FIELDS = [
        'id',
        'is_active',
        'deleted_at',
        'password_hash',
        'created_at',
        'updated_at',
    ];

    private const DISALLOWED_UPDATE_FIELDS = [
        'id',
        'is_active',
        'deleted_at',
        'password',
        'password_hash',
        'created_at',
        'updated_at',
    ];

    private PDO $pdo;
    private UserModel $users;
    private AuthTokenModel $tokens;

    public function __construct(
        ?PDO $pdo = null,
        ?UserModel $users = null,
        ?AuthTokenModel $tokens = null
    ) {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->users = $users ?? new UserModel($this->pdo);
        $this->tokens = $tokens ?? new AuthTokenModel($this->pdo);
    }

    /**
     * List non-deleted REPORTER and TECHNICIAN accounts with search, role filtering, and pagination.
     *
     * @param array<string, mixed> $query
     * @return array{users: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listUsers(array $query): array
    {
        $rawSearch = $query['search'] ?? ($query['keyword'] ?? null);
        $search = is_string($rawSearch) ? trim($rawSearch) : null;
        if ($search === '') {
            $search = null;
        }

        $role = null;
        if (array_key_exists('role', $query) && trim((string) $query['role']) !== '') {
            $candidateRole = strtoupper(trim((string) $query['role']));
            if (!in_array($candidateRole, UserModel::MANAGED_ROLES, true)) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'role' => ['The role filter must be one of: REPORTER, TECHNICIAN.'],
                ]);
            }
            $role = $candidateRole;
        }

        $page = $this->parsePositiveIntParam($query, 'page', 1, 1, 100000);
        $perPage = $this->parsePositiveIntParam($query, 'per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE);

        $result = $this->users->listManagedUsers($search, $role, $page, $perPage);
        $total = $result['total'];

        return [
            'users' => $result['items'],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * Retrieve a single non-deleted REPORTER or TECHNICIAN account.
     *
     * @return array{user: array<string, mixed>}
     */
    public function getUser(int $userId): array
    {
        $target = $this->requireNonDeletedTarget($userId);

        return ['user' => UserModel::sanitize($target)];
    }

    /**
     * Create a new REPORTER or TECHNICIAN account on behalf of an Admin.
     *
     * @param array<string, mixed> $payload
     * @return array{user: array<string, mixed>}
     */
    public function createUser(array $payload): array
    {
        $this->rejectDisallowedFields($payload, self::DISALLOWED_CREATE_FIELDS);
        $this->rejectAdminRoleAttempt($payload);

        $validated = Validator::validateOrFail($payload, [
            'name' => 'required|string|min:2|max:150',
            'email' => 'required|email|max:191',
            'password' => 'required|string|min:8|max:255',
            'role' => 'required|string|in:REPORTER,TECHNICIAN',
        ]);

        $name = trim((string) $validated['name']);
        if (mb_strlen($name) < 2) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'name' => ['The name field must be at least 2 characters.'],
            ]);
        }

        $email = strtolower(trim((string) $validated['email']));
        $passwordHash = password_hash((string) $validated['password'], PASSWORD_DEFAULT);
        $role = (string) $validated['role'];

        try {
            $created = Database::transaction(function () use ($name, $email, $passwordHash, $role): array {
                if ($this->users->emailExists($email)) {
                    throw HttpException::conflict('Email address is already registered or reserved.');
                }

                return $this->users->createManagedUser($name, $email, $passwordHash, $role);
            }, $this->pdo);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw HttpException::conflict('Email address is already registered or reserved.');
            }
            throw $exception;
        }

        return ['user' => $created];
    }

    /**
     * Partially update name, email, and/or role (REPORTER <-> TECHNICIAN) for a user.
     *
     * @param array<string, mixed> $payload
     * @return array{user: array<string, mixed>}
     */
    public function updateUser(int $userId, array $payload): array
    {
        $this->rejectDisallowedFields($payload, self::DISALLOWED_UPDATE_FIELDS);
        $this->rejectAdminRoleAttempt($payload);

        $target = $this->requireNonDeletedTarget($userId);

        $validated = Validator::validateOrFail($payload, [
            'name' => 'optional|string|min:2|max:150',
            'email' => 'optional|email|max:191',
            'role' => 'optional|string|in:REPORTER,TECHNICIAN',
        ]);

        $updates = [];
        if (array_key_exists('name', $validated)) {
            $cleanName = trim((string) $validated['name']);
            if (mb_strlen($cleanName) < 2) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'name' => ['The name field must be at least 2 characters.'],
                ]);
            }
            $updates['name'] = $cleanName;
        }

        if (array_key_exists('email', $validated)) {
            $updates['email'] = strtolower(trim((string) $validated['email']));
        }

        if (array_key_exists('role', $validated)) {
            $updates['role'] = (string) $validated['role'];
        }

        if ($updates === []) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'payload' => ['Provide at least one field to update: name, email, or role.'],
            ]);
        }

        try {
            $updated = Database::transaction(function () use ($userId, $updates, $target): array {
                if (
                    array_key_exists('email', $updates)
                    && $updates['email'] !== strtolower((string) $target['email'])
                    && $this->users->emailExistsExcept($updates['email'], $userId)
                ) {
                    throw HttpException::conflict('Email address is already registered or reserved.');
                }

                $result = $this->users->updateProfile($userId, $updates);
                if ($result === null) {
                    throw HttpException::notFound('User account not found.');
                }

                return $result;
            }, $this->pdo);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw HttpException::conflict('Email address is already registered or reserved.');
            }
            throw $exception;
        }

        return ['user' => $updated];
    }

    /**
     * Disable or reactivate a REPORTER or TECHNICIAN account, revoking all refresh tokens on disable.
     *
     * @param array<string, mixed> $payload
     * @return array{user: array<string, mixed>}
     */
    public function updateUserStatus(int $userId, array $payload): array
    {
        $validated = Validator::validateOrFail($payload, [
            'is_active' => 'required|boolean',
        ]);

        $targetActive = (bool) $validated['is_active'];
        $target = $this->requireAnyTarget($userId);

        if ($target['deleted_at'] !== null) {
            throw HttpException::conflict('Soft-deleted user accounts cannot be reactivated or modified.');
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        $updatedUser = Database::transaction(function () use ($userId, $targetActive, $nowUtc): array {
            $this->users->updateActiveStatus($userId, $targetActive);

            if (!$targetActive) {
                $this->tokens->revokeAllForUser($userId, $nowUtc);
            }

            $refreshed = $this->users->findById($userId);
            if ($refreshed === null || $refreshed['deleted_at'] !== null) {
                throw HttpException::notFound('User account not found.');
            }

            return UserModel::sanitize($refreshed);
        }, $this->pdo);

        return ['user' => $updatedUser];
    }

    /**
     * Soft-delete a REPORTER or TECHNICIAN account and revoke all active refresh tokens atomically.
     *
     * @return array{id: int, deleted_at: string}
     */
    public function softDeleteUser(int $userId): array
    {
        $target = $this->requireAnyTarget($userId);

        if ($target['deleted_at'] !== null) {
            throw HttpException::conflict('User account is already soft-deleted.');
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        Database::transaction(function () use ($userId, $nowUtc): void {
            $deleted = $this->users->softDelete($userId, $nowUtc);
            if (!$deleted) {
                throw HttpException::conflict('User account is already soft-deleted.');
            }

            $this->tokens->revokeAllForUser($userId, $nowUtc);
        }, $this->pdo);

        return [
            'id' => $userId,
            'deleted_at' => $nowUtc,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireAnyTarget(int $userId): array
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw HttpException::notFound('User account not found.');
        }

        if ((string) $user['role'] === 'ADMIN') {
            throw HttpException::forbidden('Admin accounts cannot be modified or deleted through user management.');
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireNonDeletedTarget(int $userId): array
    {
        $user = $this->requireAnyTarget($userId);
        if ($user['deleted_at'] !== null) {
            throw HttpException::notFound('User account not found.');
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $payload
     * @param string[] $disallowed
     */
    private function rejectDisallowedFields(array $payload, array $disallowed): void
    {
        $errors = [];
        foreach ($disallowed as $field) {
            if (array_key_exists($field, $payload)) {
                $errors[$field] = ["The {$field} field cannot be modified through this endpoint."];
            }
        }

        if ($errors !== []) {
            throw HttpException::unprocessableEntity('Mass assignment of protected fields is not allowed.', $errors);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function rejectAdminRoleAttempt(array $payload): void
    {
        if (!array_key_exists('role', $payload)) {
            return;
        }

        $requestedRole = is_string($payload['role']) ? strtoupper(trim($payload['role'])) : $payload['role'];
        if ($requestedRole === 'ADMIN') {
            throw HttpException::forbidden('Creating or promoting an ADMIN account through user management is forbidden.');
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function parsePositiveIntParam(array $query, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $query) || trim((string) $query[$key]) === '') {
            return $default;
        }

        $parsed = filter_var((string) $query[$key], FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $min || $parsed > $max) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                $key => [sprintf('The %s parameter must be an integer between %d and %d.', $key, $min, $max)],
            ]);
        }

        return $parsed;
    }
}
