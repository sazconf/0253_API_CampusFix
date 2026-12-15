<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CategoryModel;
use App\Models\ComplaintModel;
use App\Models\ComplaintStatusHistoryModel;
use App\Models\CompletionReportModel;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Utils\ImageStorage;
use App\Validators\Validator;
use PDO;
use Throwable;

/**
 * Business logic, RBAC scoping, photo validation/cleanup, and transactions for complaints.
 */
final class ComplaintService
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    private const DISALLOWED_FIELDS = [
        'id',
        'reporter_id',
        'created_by_admin_id',
        'status',
        'admin_closure_remark',
        'photo_path',
        'created_at',
        'updated_at',
    ];

    private PDO $pdo;
    private ComplaintModel $complaints;
    private CategoryModel $categories;
    private ComplaintStatusHistoryModel $statusHistory;
    private CompletionReportModel $completionReports;
    private NotificationService $notifications;
    private ImageStorage $imageStorage;

    public function __construct(?PDO $pdo = null, ?ImageStorage $imageStorage = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->complaints = new ComplaintModel($this->pdo);
        $this->categories = new CategoryModel($this->pdo);
        $this->statusHistory = new ComplaintStatusHistoryModel($this->pdo);
        $this->completionReports = new CompletionReportModel($this->pdo);
        $this->notifications = new NotificationService($this->pdo);
        $this->imageStorage = $imageStorage ?? new ImageStorage();
    }

    /**
     * List complaints scoped by role with combined AND filters (keyword/search, status, category_id) and pagination.
     *
     * @param array<string, mixed> $query
     * @return array{complaints: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listComplaints(array $query, int $authUserId, string $authRole): array
    {
        if (!in_array($authRole, ['REPORTER', 'ADMIN'], true)) {
            throw HttpException::forbidden('Forbidden: you do not have permission to list complaints.');
        }

        $filters = [];
        if ($authRole === 'REPORTER') {
            $filters['reporter_id'] = $authUserId;
        }

        $rawSearch = $query['search'] ?? ($query['keyword'] ?? null);
        if (is_string($rawSearch) && trim($rawSearch) !== '') {
            $filters['search'] = trim($rawSearch);
        }

        if (array_key_exists('status', $query) && trim((string) $query['status']) !== '') {
            $status = strtoupper(trim((string) $query['status']));
            if (!in_array($status, ComplaintModel::STATUSES, true)) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'status' => ['Invalid complaint status filter.'],
                ]);
            }
            $filters['status'] = $status;
        }

        if (array_key_exists('category_id', $query) && trim((string) $query['category_id']) !== '') {
            $catId = filter_var((string) $query['category_id'], FILTER_VALIDATE_INT);
            if ($catId === false || $catId <= 0) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'category_id' => ['The category_id filter must be a positive integer.'],
                ]);
            }
            $filters['category_id'] = $catId;
        }

        $page = $this->parsePositiveIntParam($query, 'page', 1, 1, 100000);
        $perPage = $this->parsePositiveIntParam($query, 'per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE);

        $result = $this->complaints->listFiltered($filters, $page, $perPage);
        $total = $result['total'];

        return [
            'complaints' => $result['items'],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * Retrieve single complaint details enforcing REPORTER ownership and TECHNICIAN active assignment.
     *
     * @return array{complaint: array<string, mixed>}
     */
    public function getComplaint(int $complaintId, int $authUserId, string $authRole): array
    {
        $row = $this->complaints->findByIdWithRelations($complaintId);
        if ($row === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $this->assertCanViewComplaint($row, $authUserId, $authRole);

        $reports = $this->completionReports->findByComplaintId($complaintId);

        return [
            'complaint' => ComplaintModel::formatForApi($row, $reports),
        ];
    }

    /**
     * Create a new complaint as REPORTER or ADMIN, record initial status history, and notify active Admins.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $files
     * @return array{complaint: array<string, mixed>}
     */
    public function createComplaint(array $payload, array $files, int $authUserId, string $authRole): array
    {
        if (!in_array($authRole, ['REPORTER', 'ADMIN'], true)) {
            throw HttpException::forbidden('Only REPORTER and ADMIN users may submit complaints.');
        }

        $this->rejectDisallowedFields($payload);

        $validated = Validator::validateOrFail($payload, [
            'category_id' => 'required|integer|min:1',
            'title' => 'required|string|min:3|max:200',
            'description' => 'required|string|min:3|max:5000',
            'location' => 'required|string|min:2|max:200',
        ]);

        $title = trim((string) $validated['title']);
        $description = trim((string) $validated['description']);
        $location = trim((string) $validated['location']);
        $categoryId = (int) $validated['category_id'];

        $textErrors = [];
        if (mb_strlen($title) < 3) {
            $textErrors['title'][] = 'The title field must be at least 3 characters.';
        }
        if (mb_strlen($description) < 3) {
            $textErrors['description'][] = 'The description field must be at least 3 characters.';
        }
        if (mb_strlen($location) < 2) {
            $textErrors['location'][] = 'The location field must be at least 2 characters.';
        }
        if ($textErrors !== []) {
            throw HttpException::unprocessableEntity('Validation failed.', $textErrors);
        }

        if (!$this->categories->exists($categoryId)) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'category_id' => ['The selected category_id does not exist.'],
            ]);
        }

        $storedPhotoPath = null;
        if (isset($files['photo']) && is_array($files['photo'])) {
            $uploadErr = (int) ($files['photo']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($uploadErr !== UPLOAD_ERR_NO_FILE) {
                $storedPhotoPath = $this->imageStorage->store($files['photo'], 'complaints');
            }
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $reporterId = $authRole === 'REPORTER' ? $authUserId : null;
        $adminCreatorId = $authRole === 'ADMIN' ? $authUserId : null;

        try {
            $complaintId = Database::transaction(function () use (
                $reporterId,
                $adminCreatorId,
                $categoryId,
                $title,
                $description,
                $location,
                $storedPhotoPath,
                $authUserId,
                $nowUtc
            ): int {
                $id = $this->complaints->create([
                    'reporter_id' => $reporterId,
                    'created_by_admin_id' => $adminCreatorId,
                    'category_id' => $categoryId,
                    'title' => $title,
                    'description' => $description,
                    'location' => $location,
                    'photo_path' => $storedPhotoPath,
                    'status' => 'UNDER_REVIEW',
                    'created_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

                $this->statusHistory->record(
                    $id,
                    $authUserId,
                    null,
                    'UNDER_REVIEW',
                    null,
                    $nowUtc
                );

                $this->notifications->notifyActiveAdmins(
                    $id,
                    'New Complaint Submitted',
                    sprintf('A new facility complaint "%s" at %s requires review.', $title, $location)
                );

                return $id;
            }, $this->pdo);
        } catch (Throwable $exception) {
            if ($storedPhotoPath !== null) {
                $this->imageStorage->delete($storedPhotoPath);
            }
            throw $exception;
        }

        $created = $this->complaints->findByIdWithRelations($complaintId);
        if ($created === null) {
            throw HttpException::internalServerError('Failed to retrieve created complaint.');
        }

        return [
            'complaint' => ComplaintModel::formatForApi($created, []),
        ];
    }

    /**
     * Allow Admin to update permitted complaint fields without altering status history.
     *
     * @param array<string, mixed> $payload
     * @return array{complaint: array<string, mixed>}
     */
    public function updateComplaint(int $complaintId, array $payload): array
    {
        $this->rejectDisallowedFields($payload);

        $validated = Validator::validateOrFail($payload, [
            'category_id' => 'optional|integer|min:1',
            'title' => 'optional|string|min:3|max:200',
            'description' => 'optional|string|min:3|max:5000',
            'location' => 'optional|string|min:2|max:200',
        ]);

        $updates = [];
        $textErrors = [];
        if (array_key_exists('title', $validated)) {
            $clean = trim((string) $validated['title']);
            if (mb_strlen($clean) < 3) {
                $textErrors['title'][] = 'The title field must be at least 3 characters.';
            }
            $updates['title'] = $clean;
        }
        if (array_key_exists('description', $validated)) {
            $clean = trim((string) $validated['description']);
            if (mb_strlen($clean) < 3) {
                $textErrors['description'][] = 'The description field must be at least 3 characters.';
            }
            $updates['description'] = $clean;
        }
        if (array_key_exists('location', $validated)) {
            $clean = trim((string) $validated['location']);
            if (mb_strlen($clean) < 2) {
                $textErrors['location'][] = 'The location field must be at least 2 characters.';
            }
            $updates['location'] = $clean;
        }
        if (array_key_exists('category_id', $validated)) {
            $catId = (int) $validated['category_id'];
            if (!$this->categories->exists($catId)) {
                $textErrors['category_id'][] = 'The selected category_id does not exist.';
            }
            $updates['category_id'] = $catId;
        }

        if ($textErrors !== []) {
            throw HttpException::unprocessableEntity('Validation failed.', $textErrors);
        }

        if ($updates === []) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'payload' => ['Provide at least one field to update: category_id, title, description, or location.'],
            ]);
        }

        Database::transaction(function () use ($complaintId, $updates): void {
            $existing = $this->complaints->findRawById($complaintId, true);
            if ($existing === null) {
                throw HttpException::notFound('Complaint not found.');
            }

            $this->complaints->updateFields($complaintId, $updates);
        }, $this->pdo);

        $refreshed = $this->complaints->findByIdWithRelations($complaintId);
        if ($refreshed === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $reports = $this->completionReports->findByComplaintId($complaintId);

        return [
            'complaint' => ComplaintModel::formatForApi($refreshed, $reports),
        ];
    }

    /**
     * Permanently hard-delete a complaint (cascading dependent records) and remove unreferenced photos.
     *
     * @return array{id: int, deleted: bool}
     */
    public function deleteComplaint(int $complaintId): array
    {
        $photoPaths = Database::transaction(function () use ($complaintId): array {
            $existing = $this->complaints->findRawById($complaintId, true);
            if ($existing === null) {
                throw HttpException::notFound('Complaint not found.');
            }

            $paths = $this->complaints->collectPhotoPaths($complaintId);
            $deleted = $this->complaints->deleteById($complaintId);
            if (!$deleted) {
                throw HttpException::notFound('Complaint not found.');
            }

            return $paths;
        }, $this->pdo);

        foreach ($photoPaths as $relativePath) {
            if (!$this->complaints->isPhotoPathReferenced($relativePath)) {
                $this->imageStorage->delete($relativePath);
            }
        }

        return [
            'id' => $complaintId,
            'deleted' => true,
        ];
    }

    /**
     * Verify whether caller role & ownership/assignment permit reading this complaint.
     *
     * @param array<string, mixed> $complaintRow
     */
    public function assertCanViewComplaint(array $complaintRow, int $authUserId, string $authRole): void
    {
        if ($authRole === 'ADMIN') {
            return;
        }

        if ($authRole === 'REPORTER') {
            if ($complaintRow['reporter_id'] !== null && (int) $complaintRow['reporter_id'] === $authUserId) {
                return;
            }
            throw HttpException::forbidden('You may only access your own submitted complaints.');
        }

        if ($authRole === 'TECHNICIAN') {
            if (
                isset($complaintRow['assigned_technician_id'])
                && $complaintRow['assigned_technician_id'] !== null
                && (int) $complaintRow['assigned_technician_id'] === $authUserId
            ) {
                return;
            }
            throw HttpException::forbidden('You may only access complaints currently assigned to you.');
        }

        throw HttpException::forbidden('Forbidden.');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function rejectDisallowedFields(array $payload): void
    {
        $errors = [];
        foreach (self::DISALLOWED_FIELDS as $field) {
            if (array_key_exists($field, $payload)) {
                $errors[$field] = ["The {$field} field cannot be set directly through this endpoint."];
            }
        }

        if ($errors !== []) {
            throw HttpException::unprocessableEntity('Mass assignment of protected fields is not allowed.', $errors);
        }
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
