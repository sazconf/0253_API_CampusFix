<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationModel;
use App\Utils\Database;
use App\Utils\HttpException;
use PDO;

/**
 * Coordinates database-backed notification dispatch and user notification retrieval/read marking.
 */
final class NotificationService
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    private NotificationModel $notifications;

    public function __construct(?PDO $pdo = null, ?NotificationModel $notifications = null)
    {
        $conn = $pdo ?? Database::getConnection();
        $this->notifications = $notifications ?? new NotificationModel($conn);
    }

    /**
     * Create one notification per active Admin account.
     */
    public function notifyActiveAdmins(?int $complaintId, string $title, string $message): int
    {
        $adminIds = $this->notifications->findActiveAdminIds();
        $count = 0;
        foreach ($adminIds as $adminId) {
            $this->notifications->create($adminId, $complaintId, $title, $message);
            $count++;
        }

        return $count;
    }

    /**
     * Create a notification for a single recipient user.
     */
    public function notifyUser(int $userId, ?int $complaintId, string $title, string $message): int
    {
        return $this->notifications->create($userId, $complaintId, $title, $message);
    }

    /**
     * List notifications belonging exclusively to $userId (newest first).
     *
     * @param array<string, mixed> $query
     * @return array{notifications: array<int, array<string, mixed>>, pagination: array<string, int>, unread_count: int}
     */
    public function listForUser(int $userId, array $query): array
    {
        $page = $this->parsePositiveIntParam($query, 'page', 1, 1, 100000);
        $perPage = $this->parsePositiveIntParam($query, 'per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE);

        $result = $this->notifications->listByUser($userId, $page, $perPage);
        $total = $result['total'];
        $unreadCount = $this->notifications->countUnreadByUser($userId);

        return [
            'notifications' => $result['items'],
            'unread_count' => $unreadCount,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * Idempotently mark a notification as read if owned by $userId.
     *
     * @return array{notification: array<string, mixed>}
     */
    public function markRead(int $notificationId, int $userId): array
    {
        $existing = $this->notifications->findByIdForUser($notificationId, $userId);
        if ($existing === null) {
            throw HttpException::notFound('Notification not found.');
        }

        if (!$existing['is_read']) {
            $this->notifications->markAsRead($notificationId, $userId, gmdate('Y-m-d H:i:s'));
            $existing = $this->notifications->findByIdForUser($notificationId, $userId) ?? $existing;
        }

        return ['notification' => $existing];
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
