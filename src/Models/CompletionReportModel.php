<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model for completion_reports preserving historical submissions and Admin review state.
 */
final class CompletionReportModel
{
    /** @var string[] */
    public const REVIEW_STATUSES = ['PENDING', 'APPROVED', 'REWORK_REQUESTED'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    public function create(
        int $complaintId,
        int $technicianId,
        string $photoPath,
        string $remark,
        ?string $submittedAtUtc = null
    ): int {
        $timestamp = $submittedAtUtc ?? gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "INSERT INTO completion_reports
                (complaint_id, technician_id, photo_path, remark, submitted_at, review_status, review_remark, reviewed_by_admin_id, reviewed_at)
             VALUES
                (:complaint_id, :technician_id, :photo_path, :remark, :submitted_at, 'PENDING', NULL, NULL, NULL)"
        );
        $stmt->execute([
            'complaint_id' => $complaintId,
            'technician_id' => $technicianId,
            'photo_path' => $photoPath,
            'remark' => $remark,
            'submitted_at' => $timestamp,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, tech.name AS technician_name, adm.name AS reviewed_by_admin_name
             FROM completion_reports r
             INNER JOIN users tech ON tech.id = r.technician_id
             LEFT JOIN users adm ON adm.id = r.reviewed_by_admin_id
             WHERE r.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Retrieve all completion reports for a complaint ordered chronologically.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByComplaintId(int $complaintId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, tech.name AS technician_name, adm.name AS reviewed_by_admin_name
             FROM completion_reports r
             INNER JOIN users tech ON tech.id = r.technician_id
             LEFT JOIN users adm ON adm.id = r.reviewed_by_admin_id
             WHERE r.complaint_id = :complaint_id
             ORDER BY r.submitted_at ASC, r.id ASC'
        );
        $stmt->execute(['complaint_id' => $complaintId]);

        $items = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::formatForApi($row);
        }

        return $items;
    }

    /**
     * Lock the most recent PENDING completion report for a complaint during Admin review.
     *
     * @return array<string, mixed>|null
     */
    public function findLatestPendingByComplaintId(int $complaintId, bool $forUpdate = false): ?array
    {
        $sql = "SELECT * FROM completion_reports
                WHERE complaint_id = :complaint_id AND review_status = 'PENDING'
                ORDER BY submitted_at DESC, id DESC
                LIMIT 1";
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['complaint_id' => $complaintId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Check whether any completion report (e.g. PENDING or APPROVED) exists for a complaint.
     */
    public function existsForComplaint(int $complaintId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM completion_reports WHERE complaint_id = :complaint_id LIMIT 1'
        );
        $stmt->execute(['complaint_id' => $complaintId]);

        return $stmt->fetchColumn() !== false;
    }

    public function updateReview(
        int $reportId,
        string $reviewStatus,
        ?string $reviewRemark,
        int $adminId,
        ?string $reviewedAtUtc = null
    ): bool {
        $timestamp = $reviewedAtUtc ?? gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE completion_reports
             SET review_status = :review_status,
                 review_remark = :review_remark,
                 reviewed_by_admin_id = :reviewed_by_admin_id,
                 reviewed_at = :reviewed_at
             WHERE id = :id'
        );
        $stmt->execute([
            'review_status' => $reviewStatus,
            'review_remark' => $reviewRemark,
            'reviewed_by_admin_id' => $adminId,
            'reviewed_at' => $timestamp,
            'id' => $reportId,
        ]);

        return $stmt->rowCount() >= 0;
    }

    /**
     * Format completion report for JSON output without exposing internal filesystem paths.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatForApi(array $row): array
    {
        $id = (int) $row['id'];
        return [
            'id' => $id,
            'complaint_id' => (int) $row['complaint_id'],
            'technician_id' => (int) $row['technician_id'],
            'technician_name' => isset($row['technician_name']) ? (string) $row['technician_name'] : null,
            'photo_url' => "/api/v1/completion-reports/{$id}/photo",
            'remark' => (string) $row['remark'],
            'submitted_at' => (string) $row['submitted_at'],
            'review_status' => (string) $row['review_status'],
            'review_remark' => $row['review_remark'] !== null ? (string) $row['review_remark'] : null,
            'reviewed_by_admin_id' => $row['reviewed_by_admin_id'] !== null ? (int) $row['reviewed_by_admin_id'] : null,
            'reviewed_by_admin_name' => isset($row['reviewed_by_admin_name']) && $row['reviewed_by_admin_name'] !== null
                ? (string) $row['reviewed_by_admin_name']
                : null,
            'reviewed_at' => $row['reviewed_at'] !== null ? (string) $row['reviewed_at'] : null,
        ];
    }
}
