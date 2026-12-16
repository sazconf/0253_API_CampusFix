<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DashboardModel;
use App\Utils\Database;
use App\Utils\HttpException;
use PDO;

/**
 * Computes database-backed dashboard summaries scoped by authenticated canonical role.
 */
final class DashboardService
{
    private DashboardModel $dashboards;

    public function __construct(?PDO $pdo = null, ?DashboardModel $dashboards = null)
    {
        $conn = $pdo ?? Database::getConnection();
        $this->dashboards = $dashboards ?? new DashboardModel($conn);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSummary(int $authUserId, string $authRole): array
    {
        return match ($authRole) {
            'REPORTER' => $this->dashboards->getReporterSummary($authUserId),
            'ADMIN' => $this->dashboards->getAdminSummary(),
            'TECHNICIAN' => $this->dashboards->getTechnicianSummary($authUserId),
            default => throw HttpException::forbidden('Unsupported role for dashboard summary.'),
        };
    }
}
