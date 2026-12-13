<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model for the users table.
 */
final class UserModel
{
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
     * Insert a new public REPORTER account and return its sanitized representation.
     *
     * @return array<string, mixed>
     */
    public function createReporter(string $name, string $email, string $passwordHash): array
    {
        $nowUtc = gmdate('Y-m-d H:i:s');
        $normalizedEmail = strtolower(trim($email));

        $stmt = $this->pdo->prepare(
            "INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
             VALUES (:name, :email, :password_hash, 'REPORTER', 1, NULL, :created_at, :updated_at)"
        );
        $stmt->execute([
            'name' => trim($name),
            'email' => $normalizedEmail,
            'password_hash' => $passwordHash,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $created = $this->findById($id);

        return $created !== null
            ? self::sanitize($created)
            : [
                'id' => $id,
                'name' => trim($name),
                'email' => $normalizedEmail,
                'role' => 'REPORTER',
                'is_active' => true,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ];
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
