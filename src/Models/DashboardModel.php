<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * Aggregate SQL data-access model for role-specific Reporter, Admin, and Technician dashboards.
 */
final class DashboardModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * @return array<string, mixed>
     */
    public function getReporterSummary(int $reporterId, int $recentLimit = 5): array
    {
        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'UNDER_REVIEW' THEN 1 ELSE 0 END), 0) AS under_review,
                    COALESCE(SUM(CASE WHEN status = 'ASSIGNED_IN_PROGRESS' THEN 1 ELSE 0 END), 0) AS assigned_in_progress,
                    COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed,
                    COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN 1 ELSE 0 END), 0) AS closed
             FROM complaints
             WHERE reporter_id = :reporter_id"
        );
        $countStmt->bindValue(':reporter_id', $reporterId, PDO::PARAM_INT);
        $countStmt->execute();
        $counts = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $recentStmt = $this->pdo->prepare(
            'SELECT c.*,
                    ccat.name AS category_name,
                    ccat.description AS category_description,
                    rep.name AS reporter_name,
                    adm.name AS created_by_admin_name,
                    a.id AS assignment_id,
                    a.technician_id AS assigned_technician_id,
                    a.assigned_by_admin_id AS assigned_by_admin_id,
                    a.assigned_at AS assigned_at,
                    tech.name AS assigned_technician_name,
                    tech.email AS assigned_technician_email
             FROM complaints c
             INNER JOIN complaint_categories ccat ON ccat.id = c.category_id
             LEFT JOIN users rep ON rep.id = c.reporter_id
             LEFT JOIN users adm ON adm.id = c.created_by_admin_id
             LEFT JOIN assignments a ON a.complaint_id = c.id
             LEFT JOIN users tech ON tech.id = a.technician_id
             WHERE c.reporter_id = :reporter_id
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT :limit'
        );
        $recentStmt->bindValue(':reporter_id', $reporterId, PDO::PARAM_INT);
        $recentStmt->bindValue(':limit', $recentLimit, PDO::PARAM_INT);
        $recentStmt->execute();

        $recentComplaints = [];
        while ($row = $recentStmt->fetch(PDO::FETCH_ASSOC)) {
            $recentComplaints[] = ComplaintModel::formatForApi($row);
        }

        return [
            'role' => 'REPORTER',
            'counts' => [
                'total' => (int) ($counts['total'] ?? 0),
                'under_review' => (int) ($counts['under_review'] ?? 0),
                'assigned_in_progress' => (int) ($counts['assigned_in_progress'] ?? 0),
                'completed' => (int) ($counts['completed'] ?? 0),
                'closed' => (int) ($counts['closed'] ?? 0),
            ],
            'recent_complaints' => $recentComplaints,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdminSummary(int $recentLimit = 5): array
    {
        $complaintStmt = $this->pdo->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'UNDER_REVIEW' THEN 1 ELSE 0 END), 0) AS under_review,
                    COALESCE(SUM(CASE WHEN status = 'ASSIGNED_IN_PROGRESS' THEN 1 ELSE 0 END), 0) AS assigned_in_progress,
                    COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed,
                    COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN 1 ELSE 0 END), 0) AS closed
             FROM complaints"
        );
        $cCounts = $complaintStmt !== false ? ($complaintStmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        $userStmt = $this->pdo->query(
            "SELECT COUNT(*) AS total_eligible_users,
                    COALESCE(SUM(CASE WHEN role = 'REPORTER' THEN 1 ELSE 0 END), 0) AS reporters,
                    COALESCE(SUM(CASE WHEN role = 'TECHNICIAN' THEN 1 ELSE 0 END), 0) AS technicians,
                    COALESCE(SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END), 0) AS active_users
             FROM users
             WHERE deleted_at IS NULL
               AND role IN ('REPORTER', 'TECHNICIAN')"
        );
        $uCounts = $userStmt !== false ? ($userStmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        $recentStmt = $this->pdo->prepare(
            'SELECT c.*,
                    ccat.name AS category_name,
                    ccat.description AS category_description,
                    rep.name AS reporter_name,
                    adm.name AS created_by_admin_name,
                    a.id AS assignment_id,
                    a.technician_id AS assigned_technician_id,
                    a.assigned_by_admin_id AS assigned_by_admin_id,
                    a.assigned_at AS assigned_at,
                    tech.name AS assigned_technician_name,
                    tech.email AS assigned_technician_email
             FROM complaints c
             INNER JOIN complaint_categories ccat ON ccat.id = c.category_id
             LEFT JOIN users rep ON rep.id = c.reporter_id
             LEFT JOIN users adm ON adm.id = c.created_by_admin_id
             LEFT JOIN assignments a ON a.complaint_id = c.id
             LEFT JOIN users tech ON tech.id = a.technician_id
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT :limit'
        );
        $recentStmt->bindValue(':limit', $recentLimit, PDO::PARAM_INT);
        $recentStmt->execute();

        $recentComplaints = [];
        while ($row = $recentStmt->fetch(PDO::FETCH_ASSOC)) {
            $recentComplaints[] = ComplaintModel::formatForApi($row);
        }

        return [
            'role' => 'ADMIN',
            'counts' => [
                'total' => (int) ($cCounts['total'] ?? 0),
                'under_review' => (int) ($cCounts['under_review'] ?? 0),
                'assigned_in_progress' => (int) ($cCounts['assigned_in_progress'] ?? 0),
                'completed' => (int) ($cCounts['completed'] ?? 0),
                'closed' => (int) ($cCounts['closed'] ?? 0),
            ],
            'users' => [
                'total_eligible_users' => (int) ($uCounts['total_eligible_users'] ?? 0),
                'reporters' => (int) ($uCounts['reporters'] ?? 0),
                'technicians' => (int) ($uCounts['technicians'] ?? 0),
                'active_users' => (int) ($uCounts['active_users'] ?? 0),
            ],
            'recent_complaints' => $recentComplaints,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getTechnicianSummary(int $technicianId, int $recentLimit = 5): array
    {
        $taskStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN c.status = 'ASSIGNED_IN_PROGRESS' THEN 1 ELSE 0 END), 0) AS active_assigned_tasks,
                    COALESCE(SUM(CASE WHEN c.status = 'COMPLETED' THEN 1 ELSE 0 END), 0) AS completed_tasks,
                    COALESCE(SUM(CASE WHEN c.status = 'CLOSED' THEN 1 ELSE 0 END), 0) AS closed_tasks
             FROM assignments a
             INNER JOIN complaints c ON c.id = a.complaint_id
             WHERE a.technician_id = :technician_id"
        );
        $taskStmt->bindValue(':technician_id', $technicianId, PDO::PARAM_INT);
        $taskStmt->execute();
        $tCounts = $taskStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $reportStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_reports_submitted,
                    COALESCE(SUM(CASE WHEN review_status = 'PENDING' THEN 1 ELSE 0 END), 0) AS pending_reports,
                    COALESCE(SUM(CASE WHEN review_status = 'APPROVED' THEN 1 ELSE 0 END), 0) AS approved_reports,
                    COALESCE(SUM(CASE WHEN review_status = 'REWORK_REQUESTED' THEN 1 ELSE 0 END), 0) AS rework_requested
             FROM completion_reports
             WHERE technician_id = :technician_id"
        );
        $reportStmt->bindValue(':technician_id', $technicianId, PDO::PARAM_INT);
        $reportStmt->execute();
        $rCounts = $reportStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $recentStmt = $this->pdo->prepare(
            "SELECT c.*,
                    ccat.name AS category_name,
                    ccat.description AS category_description,
                    rep.name AS reporter_name,
                    adm.name AS created_by_admin_name,
                    a.id AS assignment_id,
                    a.technician_id AS assigned_technician_id,
                    a.assigned_by_admin_id AS assigned_by_admin_id,
                    a.assigned_at AS assigned_at,
                    tech.name AS assigned_technician_name,
                    tech.email AS assigned_technician_email
             FROM assignments a
             INNER JOIN complaints c ON c.id = a.complaint_id
             INNER JOIN complaint_categories ccat ON ccat.id = c.category_id
             LEFT JOIN users rep ON rep.id = c.reporter_id
             LEFT JOIN users adm ON adm.id = c.created_by_admin_id
             INNER JOIN users tech ON tech.id = a.technician_id
             WHERE a.technician_id = :technician_id
               AND c.status = 'ASSIGNED_IN_PROGRESS'
             ORDER BY a.assigned_at DESC, c.id DESC
             LIMIT :limit"
        );
        $recentStmt->bindValue(':technician_id', $technicianId, PDO::PARAM_INT);
        $recentStmt->bindValue(':limit', $recentLimit, PDO::PARAM_INT);
        $recentStmt->execute();

        $recentTasks = [];
        while ($row = $recentStmt->fetch(PDO::FETCH_ASSOC)) {
            $recentTasks[] = ComplaintModel::formatForApi($row);
        }

        return [
            'role' => 'TECHNICIAN',
            'counts' => [
                'active_assigned_tasks' => (int) ($tCounts['active_assigned_tasks'] ?? 0),
                'completed_tasks' => (int) ($tCounts['completed_tasks'] ?? 0),
                'closed_tasks' => (int) ($tCounts['closed_tasks'] ?? 0),
                'total_reports_submitted' => (int) ($rCounts['total_reports_submitted'] ?? 0),
                'pending_reports' => (int) ($rCounts['pending_reports'] ?? 0),
                'approved_reports' => (int) ($rCounts['approved_reports'] ?? 0),
                'rework_requested' => (int) ($rCounts['rework_requested'] ?? 0),
            ],
            'recent_tasks' => $recentTasks,
        ];
    }
}
