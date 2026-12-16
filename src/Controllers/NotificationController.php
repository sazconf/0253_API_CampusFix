<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\NotificationService;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles user-scoped notification listing and idempotent mark-as-read operations.
 */
final class NotificationController
{
    private NotificationService $notifications;

    public function __construct(?NotificationService $notifications = null)
    {
        $this->notifications = $notifications ?? new NotificationService();
    }

    public function index(Request $request): Response
    {
        $userId = (int) $request->attribute('auth_user_id');
        $result = $this->notifications->listForUser($userId, $request->query());

        return Response::success(
            $result['notifications'],
            'Notifications retrieved successfully.',
            200,
            [
                'pagination' => $result['pagination'],
                'unread_count' => $result['unread_count'],
            ]
        );
    }

    public function markRead(Request $request): Response
    {
        $raw = $request->routeParam('id');
        if ($raw === null || preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            throw HttpException::badRequest('Invalid notification ID parameter.');
        }

        $userId = (int) $request->attribute('auth_user_id');
        $data = $this->notifications->markRead((int) $raw, $userId);

        return Response::success($data, 'Notification marked as read.', 200);
    }
}
