<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model for hashed opaque refresh tokens in auth_tokens.
 */
final class AuthTokenModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Persist a newly issued SHA-256 refresh token hash.
     */
    public function create(int $userId, string $tokenHash, string $expiresAtUtc): int
    {
        $nowUtc = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_tokens (user_id, token_hash, expires_at, revoked_at, created_at)
             VALUES (:user_id, :token_hash, :expires_at, NULL, :created_at)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAtUtc,
            'created_at' => $nowUtc,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Look up a refresh-token row by its SHA-256 hash, optionally acquiring a row write lock.
     *
     * @return array<string, mixed>|null
     */
    public function findByTokenHash(string $tokenHash, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM auth_tokens WHERE token_hash = :token_hash LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Atomically revoke an unrevoked refresh-token row (returns false if already revoked).
     */
    public function revokeByIdAtomic(int $id, string $revokedAtUtc): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_tokens SET revoked_at = :revoked_at WHERE id = :id AND revoked_at IS NULL'
        );
        $stmt->execute([
            'revoked_at' => $revokedAtUtc,
            'id' => $id,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Revoke all active refresh tokens owned by a user account.
     */
    public function revokeAllForUser(int $userId, string $revokedAtUtc): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_tokens SET revoked_at = :revoked_at WHERE user_id = :user_id AND revoked_at IS NULL'
        );
        $stmt->execute([
            'revoked_at' => $revokedAtUtc,
            'user_id' => $userId,
        ]);

        return $stmt->rowCount();
    }
}
