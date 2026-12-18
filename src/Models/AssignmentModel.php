<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model enforcing one active assignment row per complaint.
 */
final class AssignmentModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Find the current assignment record for a complaint, optionally acquiring a row lock.
     *
     * @return array<string, mixed>|null
     */
    public function findByComplaintId(int $complaintId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM assignments WHERE complaint_id = :complaint_id LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['complaint_id' => $complaintId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Create the complaint's assignment row on first assignment, or update it in place on reassignment.
     *
     * @return array{id: int, complaint_id: int, technician_id: int, assigned_by_admin_id: int, assigned_at: string}
     */
    public function upsertAssignment(
        int $complaintId,
        int $technicianId,
        int $adminId,
        string $assignedAtUtc
    ): array {
        $existing = $this->findByComplaintId($complaintId, true);

        if ($existing === null) {
            $insert = $this->pdo->prepare(
                'INSERT INTO assignments (complaint_id, technician_id, assigned_by_admin_id, assigned_at)
                 VALUES (:complaint_id, :technician_id, :assigned_by_admin_id, :assigned_at)'
            );
            $insert->execute([
                'complaint_id' => $complaintId,
                'technician_id' => $technicianId,
                'assigned_by_admin_id' => $adminId,
                'assigned_at' => $assignedAtUtc,
            ]);

            return [
                'id' => (int) $this->pdo->lastInsertId(),
                'complaint_id' => $complaintId,
                'technician_id' => $technicianId,
                'assigned_by_admin_id' => $adminId,
                'assigned_at' => $assignedAtUtc,
            ];
        }

        $update = $this->pdo->prepare(
            'UPDATE assignments
             SET technician_id = :technician_id,
                 assigned_by_admin_id = :assigned_by_admin_id,
                 assigned_at = :assigned_at
             WHERE complaint_id = :complaint_id'
        );
        $update->execute([
            'technician_id' => $technicianId,
            'assigned_by_admin_id' => $adminId,
            'assigned_at' => $assignedAtUtc,
            'complaint_id' => $complaintId,
        ]);

        return [
            'id' => (int) $existing['id'],
            'complaint_id' => $complaintId,
            'technician_id' => $technicianId,
            'assigned_by_admin_id' => $adminId,
            'assigned_at' => $assignedAtUtc,
        ];
    }

    /**
     * List active ASSIGNED_IN_PROGRESS complaints currently assigned to $technicianId.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listActiveTasksForTechnician(int $technicianId, int $page, int $perPage, ?string $search = null): array
    {
        $conditions = [
            'a.technician_id = :technician_id',
            "c.status = 'ASSIGNED_IN_PROGRESS'",
        ];
        $strParams = [];

        if ($search !== null && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
            $like = '%' . $escaped . '%';
            $conditions[] = '(c.title LIKE :search_title OR c.description LIKE :search_desc OR c.location LIKE :search_loc)';
            $strParams['search_title'] = $like;
            $strParams['search_desc'] = $like;
            $strParams['search_loc'] = $like;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $conditions);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM assignments a
             INNER JOIN complaints c ON c.id = a.complaint_id
             {$whereClause}"
        );
        $countStmt->bindValue(':technician_id', $technicianId, PDO::PARAM_INT);
        foreach ($strParams as $key => $value) {
            $countStmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $listStmt = $this->pdo->prepare(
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
             {$whereClause}
             ORDER BY a.assigned_at DESC, c.id DESC
             LIMIT :limit OFFSET :offset"
        );
        $listStmt->bindValue(':technician_id', $technicianId, PDO::PARAM_INT);
        foreach ($strParams as $key => $value) {
            $listStmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $listStmt->execute();

        $items = [];
        while ($row = $listStmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = ComplaintModel::formatForApi($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }
}
