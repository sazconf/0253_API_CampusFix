<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use InvalidArgumentException;
use PDO;

/**
 * PDO data-access model for the users table.
 */
final class UserModel
{
    /** @var string[] */
    public const MANAGED_ROLES = ['REPORTER', 'TECHNICIAN'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Find a user row by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Find a user row by normalized email address.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => strtolower(trim($email))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Check whether an email exists (including soft-deleted users whose emails stay reserved).
     */
    public function emailExists(string $email): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => strtolower(trim($email))]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Check whether an email exists on any account other than $excludeUserId.
     */
    public function emailExistsExcept(string $email, int $excludeUserId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :exclude_id LIMIT 1');
        $stmt->execute([
            'email' => strtolower(trim($email)),
            'exclude_id' => $excludeUserId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Insert a new public REPORTER account and return its sanitized representation.
     *
     * @return array<string, mixed>
     */
    public function createReporter(string $name, string $email, string $passwordHash): array
    {
        return $this->createManagedUser($name, $email, $passwordHash, 'REPORTER');
    }

    /**
     * Insert a new REPORTER or TECHNICIAN account and return its sanitized representation.
     *
     * @return array<string, mixed>
     */
    public function createManagedUser(string $name, string $email, string $passwordHash, string $role): array
    {
        if (!in_array($role, self::MANAGED_ROLES, true)) {
            throw new InvalidArgumentException("Unsupported managed user role: {$role}");
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $normalizedEmail = strtolower(trim($email));
        $trimmedName = trim($name);

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
             VALUES (:name, :email, :password_hash, :role, 1, NULL, :created_at, :updated_at)'
        );
        $stmt->execute([
            'name' => $trimmedName,
            'email' => $normalizedEmail,
            'password_hash' => $passwordHash,
            'role' => $role,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $created = $this->findById($id);

        return $created !== null
            ? self::sanitize($created)
            : [
                'id' => $id,
                'name' => $trimmedName,
                'email' => $normalizedEmail,
                'role' => $role,
                'is_active' => true,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ];
    }

    /**
     * List non-deleted REPORTER and TECHNICIAN users with search, role filtering, and pagination.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listManagedUsers(?string $search, ?string $role, int $page, int $perPage): array
    {
        $conditions = [
            'deleted_at IS NULL',
            "role IN ('REPORTER', 'TECHNICIAN')",
        ];
        $params = [];

        if ($role !== null && $role !== '') {
            if (!in_array($role, self::MANAGED_ROLES, true)) {
                throw new InvalidArgumentException("Unsupported role filter: {$role}");
            }
            $conditions[] = 'role = :role';
            $params['role'] = $role;
        }

        if ($search !== null && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
            $likePattern = '%' . $escaped . '%';
            $conditions[] = '(name LIKE :search_name OR email LIKE :search_email)';
            $params['search_name'] = $likePattern;
            $params['search_email'] = $likePattern;
        }

        $whereClause = implode(' AND ', $conditions);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM users WHERE {$whereClause}");
        foreach ($params as $key => $value) {
            $countStmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $listSql = "SELECT id, name, email, role, is_active, created_at, updated_at
                    FROM users
                    WHERE {$whereClause}
                    ORDER BY created_at DESC, id DESC
                    LIMIT :limit OFFSET :offset";

        $listStmt = $this->pdo->prepare($listSql);
        foreach ($params as $key => $value) {
            $listStmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $listStmt->execute();

        $items = [];
        while ($row = $listStmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::sanitize($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * Update whitelisted profile fields (name, email, role) for a non-deleted managed user.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>|null
     */
    public function updateProfile(int $id, array $fields): ?array
    {
        $assignments = [];
        $params = [
            'id' => $id,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];

        if (array_key_exists('name', $fields)) {
            $assignments[] = 'name = :name';
            $params['name'] = trim((string) $fields['name']);
        }

        if (array_key_exists('email', $fields)) {
            $assignments[] = 'email = :email';
            $params['email'] = strtolower(trim((string) $fields['email']));
        }

        if (array_key_exists('role', $fields)) {
            $role = (string) $fields['role'];
            if (!in_array($role, self::MANAGED_ROLES, true)) {
                throw new InvalidArgumentException("Unsupported managed user role: {$role}");
            }
            $assignments[] = 'role = :role';
            $params['role'] = $role;
        }

        if ($assignments === []) {
            $existing = $this->findById($id);
            return ($existing !== null && $existing['deleted_at'] === null) ? self::sanitize($existing) : null;
        }

        $assignments[] = 'updated_at = :updated_at';
        $sql = 'UPDATE users SET ' . implode(', ', $assignments) . " WHERE id = :id AND deleted_at IS NULL AND role IN ('REPORTER', 'TECHNICIAN')";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $updated = $this->findById($id);
        return ($updated !== null && $updated['deleted_at'] === null) ? self::sanitize($updated) : null;
    }

    /**
     * Enable or disable a non-deleted REPORTER or TECHNICIAN account.
     */
    public function updateActiveStatus(int $id, bool $isActive): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users
             SET is_active = :is_active, updated_at = :updated_at
             WHERE id = :id AND deleted_at IS NULL AND role IN ('REPORTER', 'TECHNICIAN')"
        );
        $stmt->execute([
            'is_active' => $isActive ? 1 : 0,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $id,
        ]);

        return $stmt->rowCount() >= 0;
    }

    /**
     * Soft-delete a REPORTER or TECHNICIAN account, preserving the row and reserved email.
     */
    public function softDelete(int $id, string $deletedAtUtc): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users
             SET deleted_at = :deleted_at, is_active = 0, updated_at = :updated_at
             WHERE id = :id AND deleted_at IS NULL AND role IN ('REPORTER', 'TECHNICIAN')"
        );
        $stmt->execute([
            'deleted_at' => $deletedAtUtc,
            'updated_at' => $deletedAtUtc,
            'id' => $id,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Strip sensitive columns such as password_hash from a user database row.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, name: string, email: string, role: string, is_active: bool, created_at: string, updated_at: string}
     */
    public static function sanitize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'is_active' => (bool) ((int) $row['is_active']),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
