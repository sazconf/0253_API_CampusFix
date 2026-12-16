<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\DashboardService;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles role-specific dashboard summary retrieval.
 */
final class DashboardController
{
    private DashboardService $dashboards;

    public function __construct(?DashboardService $dashboards = null)
    {
        $this->dashboards = $dashboards ?? new DashboardService();
    }

    public function show(Request $request): Response
    {
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $data = $this->dashboards->getSummary($userId, $role);

        return Response::success($data, 'Dashboard summary retrieved successfully.', 200);
    }
}
