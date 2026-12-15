<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model for user-scoped notifications.
 */
final class NotificationModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    public function create(
        int $userId,
        ?int $complaintId,
        string $title,
        string $message,
        ?string $createdAtUtc = null
    ): int {
        $timestamp = $createdAtUtc ?? gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO notifications (user_id, complaint_id, title, message, is_read, read_at, created_at)
             VALUES (:user_id, :complaint_id, :title, :message, 0, NULL, :created_at)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'complaint_id' => $complaintId,
            'title' => $title,
            'message' => $message,
            'created_at' => $timestamp,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return int[]
     */
    public function findActiveAdminIds(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id FROM users WHERE role = 'ADMIN' AND is_active = 1 AND deleted_at IS NULL ORDER BY id ASC"
        );

        $ids = [];
        if ($stmt !== false) {
            while ($id = $stmt->fetchColumn()) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listByUser(int $userId, int $page, int $perPage): array
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id');
        $countStmt->execute(['user_id' => $userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, complaint_id, title, message, is_read, read_at, created_at
             FROM notifications
             WHERE user_id = :user_id
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::format($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    public function countUnreadByUser(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0'
        );
        $stmt->execute(['user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, complaint_id, title, message, is_read, read_at, created_at
             FROM notifications
             WHERE id = :id AND user_id = :user_id
             LIMIT 1'
        );
        $stmt->execute([
            'id' => $id,
            'user_id' => $userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::format($row) : null;
    }

    public function markAsRead(int $id, int $userId, string $readAtUtc): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE notifications
             SET is_read = 1, read_at = COALESCE(read_at, :read_at)
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            'read_at' => $readAtUtc,
            'id' => $id,
            'user_id' => $userId,
        ]);

        return $stmt->rowCount() >= 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'complaint_id' => $row['complaint_id'] !== null ? (int) $row['complaint_id'] : null,
            'title' => (string) $row['title'],
            'message' => (string) $row['message'],
            'is_read' => (bool) ((int) $row['is_read']),
            'read_at' => $row['read_at'] !== null ? (string) $row['read_at'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }
}
