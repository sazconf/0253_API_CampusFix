<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * Immutable PDO data-access model for complaint_status_history records.
 */
final class ComplaintStatusHistoryModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    public function record(
        int $complaintId,
        int $changedByUserId,
        ?string $oldStatus,
        string $newStatus,
        ?string $remark = null,
        ?string $createdAtUtc = null
    ): int {
        $timestamp = $createdAtUtc ?? gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO complaint_status_history (complaint_id, changed_by_user_id, old_status, new_status, remark, created_at)
             VALUES (:complaint_id, :changed_by_user_id, :old_status, :new_status, :remark, :created_at)'
        );
        $stmt->execute([
            'complaint_id' => $complaintId,
            'changed_by_user_id' => $changedByUserId,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'remark' => $remark,
            'created_at' => $timestamp,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Retrieve chronological status history entries for a complaint.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByComplaintId(int $complaintId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT h.id, h.complaint_id, h.changed_by_user_id, u.name AS changed_by_name, u.role AS changed_by_role,
                    h.old_status, h.new_status, h.remark, h.created_at
             FROM complaint_status_history h
             INNER JOIN users u ON u.id = h.changed_by_user_id
             WHERE h.complaint_id = :complaint_id
             ORDER BY h.created_at ASC, h.id ASC'
        );
        $stmt->execute(['complaint_id' => $complaintId]);

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'complaint_id' => (int) $row['complaint_id'],
                'changed_by_user_id' => (int) $row['changed_by_user_id'],
                'changed_by' => [
                    'id' => (int) $row['changed_by_user_id'],
                    'name' => (string) $row['changed_by_name'],
                    'role' => (string) $row['changed_by_role'],
                ],
                'old_status' => $row['old_status'] !== null ? (string) $row['old_status'] : null,
                'new_status' => (string) $row['new_status'],
                'remark' => $row['remark'] !== null ? (string) $row['remark'] : null,
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $rows;
    }
}
