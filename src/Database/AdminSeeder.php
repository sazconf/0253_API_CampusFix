<?php

declare(strict_types=1);

namespace App\Database;

use App\Utils\Database;
use InvalidArgumentException;
use PDO;

/**
 * Controlled out-of-band Admin account seeder for CLI provisioning only.
 */
final class AdminSeeder
{
    public const MIN_PASSWORD_LENGTH = 8;

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Check whether at least one non-deleted ADMIN account already exists.
     */
    public function adminExists(): bool
    {
        $stmt = $this->pdo->query(
            "SELECT 1 FROM users WHERE role = 'ADMIN' AND deleted_at IS NULL LIMIT 1"
        );

        return $stmt !== false && $stmt->fetchColumn() !== false;
    }

    /**
     * Validate inputs and create an initial Admin account unless the email already exists.
     *
     * @return array{status: 'created'|'skipped', id: ?int, email: string, reason: ?string}
     */
    public function seed(string $name, string $email, string $password): array
    {
        $cleanName = trim($name);
        $cleanEmail = strtolower(trim($email));

        if ($cleanName === '') {
            throw new InvalidArgumentException('Admin name is required.');
        }

        if (strlen($cleanName) > 150) {
            throw new InvalidArgumentException('Admin name must not exceed 150 characters.');
        }

        if ($cleanEmail === '' || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid Admin email address is required.');
        }

        if (strlen($cleanEmail) > 191) {
            throw new InvalidArgumentException('Admin email must not exceed 191 characters.');
        }

        if (trim($password) === '' || strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Admin password must be at least %d non-whitespace characters.', self::MIN_PASSWORD_LENGTH)
            );
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        return Database::transaction(function (PDO $pdo) use ($cleanName, $cleanEmail, $passwordHash): array {
            $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $checkStmt->execute(['email' => $cleanEmail]);
            $existingId = $checkStmt->fetchColumn();

            if ($existingId !== false) {
                return [
                    'status' => 'skipped',
                    'id' => (int) $existingId,
                    'email' => $cleanEmail,
                    'reason' => 'duplicate_email',
                ];
            }

            $now = gmdate('Y-m-d H:i:s');
            $insertStmt = $pdo->prepare(
                "INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
                 VALUES (:name, :email, :password_hash, 'ADMIN', 1, NULL, :created_at, :updated_at)"
            );
            $insertStmt->execute([
                'name' => $cleanName,
                'email' => $cleanEmail,
                'password_hash' => $passwordHash,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'status' => 'created',
                'id' => (int) $pdo->lastInsertId(),
                'email' => $cleanEmail,
                'reason' => null,
            ];
        }, $this->pdo);
    }
}
