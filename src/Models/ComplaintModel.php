<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * PDO data-access model for complaints and their joined category/creator/assignment metadata.
 */
final class ComplaintModel
{
    /** @var string[] */
    public const STATUSES = [
        'UNDER_REVIEW',
        'ASSIGNED_IN_PROGRESS',
        'COMPLETED',
        'CLOSED',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Insert a new complaint record and return its generated ID.
     *
     * @param array{
     *     reporter_id: ?int,
     *     created_by_admin_id: ?int,
     *     category_id: int,
     *     title: string,
     *     description: string,
     *     location: string,
     *     photo_path: ?string,
     *     status: string,
     *     created_at?: string,
     *     updated_at?: string
     * } $data
     */
    public function create(array $data): int
    {
        $nowUtc = $data['created_at'] ?? gmdate('Y-m-d H:i:s');
        $updatedAt = $data['updated_at'] ?? $nowUtc;

        $stmt = $this->pdo->prepare(
            'INSERT INTO complaints
                (reporter_id, created_by_admin_id, category_id, title, description, location, photo_path, status, admin_closure_remark, created_at, updated_at)
             VALUES
                (:reporter_id, :created_by_admin_id, :category_id, :title, :description, :location, :photo_path, :status, NULL, :created_at, :updated_at)'
        );
        $stmt->execute([
            'reporter_id' => $data['reporter_id'],
            'created_by_admin_id' => $data['created_by_admin_id'],
            'category_id' => $data['category_id'],
            'title' => $data['title'],
            'description' => $data['description'],
            'location' => $data['location'],
            'photo_path' => $data['photo_path'],
            'status' => $data['status'],
            'created_at' => $nowUtc,
            'updated_at' => $updatedAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Lock or read raw complaint row by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findRawById(int $id, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM complaints WHERE id = :id LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetch a complaint joined with its category, creator names, and current Technician assignment.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdWithRelations(int $id): ?array
    {
        $sql = 'SELECT c.*,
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
                WHERE c.id = :id
                LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * List complaints with logical AND filtering (reporter_id, status, category_id, keyword/search) and pagination.
     *
     * @param array{reporter_id?: ?int, status?: ?string, category_id?: ?int, search?: ?string} $filters
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listFiltered(array $filters, int $page, int $perPage): array
    {
        $conditions = [];
        $strParams = [];
        $intParams = [];

        if (isset($filters['reporter_id'])) {
            $conditions[] = 'c.reporter_id = :reporter_id';
            $intParams['reporter_id'] = (int) $filters['reporter_id'];
        }

        if (isset($filters['status']) && $filters['status'] !== '') {
            $conditions[] = 'c.status = :status';
            $strParams['status'] = (string) $filters['status'];
        }

        if (isset($filters['category_id'])) {
            $conditions[] = 'c.category_id = :category_id';
            $intParams['category_id'] = (int) $filters['category_id'];
        }

        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filters['search']));
            $like = '%' . $escaped . '%';
            $conditions[] = '(c.title LIKE :search_title OR c.description LIKE :search_desc OR c.location LIKE :search_loc)';
            $strParams['search_title'] = $like;
            $strParams['search_desc'] = $like;
            $strParams['search_loc'] = $like;
        }

        $whereClause = $conditions !== [] ? ('WHERE ' . implode(' AND ', $conditions)) : '';

        $countSql = "SELECT COUNT(*) FROM complaints c {$whereClause}";
        $countStmt = $this->pdo->prepare($countSql);
        foreach ($intParams as $key => $val) {
            $countStmt->bindValue(':' . $key, $val, PDO::PARAM_INT);
        }
        foreach ($strParams as $key => $val) {
            $countStmt->bindValue(':' . $key, $val, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $listSql = "SELECT c.*,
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
                    {$whereClause}
                    ORDER BY c.created_at DESC, c.id DESC
                    LIMIT :limit OFFSET :offset";

        $listStmt = $this->pdo->prepare($listSql);
        foreach ($intParams as $key => $val) {
            $listStmt->bindValue(':' . $key, $val, PDO::PARAM_INT);
        }
        foreach ($strParams as $key => $val) {
            $listStmt->bindValue(':' . $key, $val, PDO::PARAM_STR);
        }
        $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $listStmt->execute();

        $items = [];
        while ($row = $listStmt->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::formatForApi($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * Update permitted editable complaint columns (does not change status).
     *
     * @param array<string, mixed> $fields
     */
    public function updateFields(int $id, array $fields): bool
    {
        $assignments = [];
        $params = [
            'id' => $id,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];

        if (array_key_exists('title', $fields)) {
            $assignments[] = 'title = :title';
            $params['title'] = (string) $fields['title'];
        }
        if (array_key_exists('description', $fields)) {
            $assignments[] = 'description = :description';
            $params['description'] = (string) $fields['description'];
        }
        if (array_key_exists('location', $fields)) {
            $assignments[] = 'location = :location';
            $params['location'] = (string) $fields['location'];
        }
        if (array_key_exists('category_id', $fields)) {
            $assignments[] = 'category_id = :category_id';
            $params['category_id'] = (int) $fields['category_id'];
        }

        if ($assignments === []) {
            return true;
        }

        $assignments[] = 'updated_at = :updated_at';
        $sql = 'UPDATE complaints SET ' . implode(', ', $assignments) . ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() >= 0;
    }

    public function updateStatus(
        int $id,
        string $status,
        ?string $closureRemark = null,
        bool $setClosureRemark = false
    ): bool {
        $nowUtc = gmdate('Y-m-d H:i:s');
        if ($setClosureRemark) {
            $stmt = $this->pdo->prepare(
                'UPDATE complaints SET status = :status, admin_closure_remark = :closure_remark, updated_at = :updated_at WHERE id = :id'
            );
            $stmt->execute([
                'status' => $status,
                'closure_remark' => $closureRemark,
                'updated_at' => $nowUtc,
                'id' => $id,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE complaints SET status = :status, updated_at = :updated_at WHERE id = :id'
            );
            $stmt->execute([
                'status' => $status,
                'updated_at' => $nowUtc,
                'id' => $id,
            ]);
        }

        return $stmt->rowCount() >= 0;
    }

    public function deleteById(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM complaints WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Gather all complaint and completion-report relative photo paths for cleanup after deletion.
     *
     * @return string[]
     */
    public function collectPhotoPaths(int $complaintId): array
    {
        $paths = [];

        $cStmt = $this->pdo->prepare('SELECT photo_path FROM complaints WHERE id = :id LIMIT 1');
        $cStmt->execute(['id' => $complaintId]);
        $cPath = $cStmt->fetchColumn();
        if (is_string($cPath) && trim($cPath) !== '') {
            $paths[] = $cPath;
        }

        $rStmt = $this->pdo->prepare('SELECT photo_path FROM completion_reports WHERE complaint_id = :complaint_id');
        $rStmt->execute(['complaint_id' => $complaintId]);
        while ($rPath = $rStmt->fetchColumn()) {
            if (is_string($rPath) && trim($rPath) !== '') {
                $paths[] = $rPath;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Guard against deleting a file if another complaint or completion report still references it.
     */
    public function isPhotoPathReferenced(string $relativePath): bool
    {
        $cStmt = $this->pdo->prepare('SELECT 1 FROM complaints WHERE photo_path = :path LIMIT 1');
        $cStmt->execute(['path' => $relativePath]);
        if ($cStmt->fetchColumn() !== false) {
            return true;
        }

        $rStmt = $this->pdo->prepare('SELECT 1 FROM completion_reports WHERE photo_path = :path LIMIT 1');
        $rStmt->execute(['path' => $relativePath]);

        return $rStmt->fetchColumn() !== false;
    }

    /**
     * Format a joined complaint row for JSON API output without leaking server photo_path.
     *
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>>|null $completionReports
     * @return array<string, mixed>
     */
    public static function formatForApi(array $row, ?array $completionReports = null): array
    {
        $id = (int) $row['id'];
        $hasPhoto = isset($row['photo_path']) && is_string($row['photo_path']) && trim($row['photo_path']) !== '';

        $assignment = null;
        if (isset($row['assignment_id']) && $row['assignment_id'] !== null) {
            $assignment = [
                'id' => (int) $row['assignment_id'],
                'technician_id' => (int) $row['assigned_technician_id'],
                'technician_name' => isset($row['assigned_technician_name']) ? (string) $row['assigned_technician_name'] : null,
                'technician_email' => isset($row['assigned_technician_email']) ? (string) $row['assigned_technician_email'] : null,
                'assigned_by_admin_id' => (int) $row['assigned_by_admin_id'],
                'assigned_at' => (string) $row['assigned_at'],
            ];
        }

        $formatted = [
            'id' => $id,
            'reporter_id' => $row['reporter_id'] !== null ? (int) $row['reporter_id'] : null,
            'reporter_name' => isset($row['reporter_name']) && $row['reporter_name'] !== null ? (string) $row['reporter_name'] : null,
            'created_by_admin_id' => $row['created_by_admin_id'] !== null ? (int) $row['created_by_admin_id'] : null,
            'created_by_admin_name' => isset($row['created_by_admin_name']) && $row['created_by_admin_name'] !== null ? (string) $row['created_by_admin_name'] : null,
            'category_id' => (int) $row['category_id'],
            'category' => [
                'id' => (int) $row['category_id'],
                'name' => (string) ($row['category_name'] ?? ''),
                'description' => isset($row['category_description']) ? (string) $row['category_description'] : null,
            ],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'location' => (string) $row['location'],
            'has_photo' => $hasPhoto,
            'photo_url' => $hasPhoto ? "/api/v1/complaints/{$id}/photo" : null,
            'status' => (string) $row['status'],
            'admin_closure_remark' => $row['admin_closure_remark'] !== null ? (string) $row['admin_closure_remark'] : null,
            'assignment' => $assignment,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];

        if ($completionReports !== null) {
            $formatted['completion_reports'] = $completionReports;
        }

        return $formatted;
    }
}
