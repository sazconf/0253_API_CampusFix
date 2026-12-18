<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AssignmentModel;
use App\Models\ComplaintModel;
use App\Models\ComplaintStatusHistoryModel;
use App\Models\UserModel;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Validators\Validator;
use PDO;

/**
 * Business rules and transactions for complaint Technician assignment and task listing.
 */
final class AssignmentService
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    private PDO $pdo;
    private AssignmentModel $assignments;
    private ComplaintModel $complaints;
    private UserModel $users;
    private ComplaintStatusHistoryModel $statusHistory;
    private NotificationService $notifications;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->assignments = new AssignmentModel($this->pdo);
        $this->complaints = new ComplaintModel($this->pdo);
        $this->users = new UserModel($this->pdo);
        $this->statusHistory = new ComplaintStatusHistoryModel($this->pdo);
        $this->notifications = new NotificationService($this->pdo);
    }

    /**
     * Assign or reassign a complaint to an active, non-deleted TECHNICIAN atomically.
     *
     * @param array<string, mixed> $payload
     * @return array{complaint: array<string, mixed>, reassigned: bool}
     */
    public function assignTechnician(int $complaintId, array $payload, int $adminId): array
    {
        $validated = Validator::validateOrFail($payload, [
            'technician_id' => 'required|integer|min:1',
        ]);
        $technicianId = (int) $validated['technician_id'];
        $nowUtc = gmdate('Y-m-d H:i:s');

        $reassigned = Database::transaction(function () use ($complaintId, $technicianId, $adminId, $nowUtc): bool {
            $complaint = $this->complaints->findRawById($complaintId, true);
            if ($complaint === null) {
                throw HttpException::notFound('Complaint not found.');
            }

            $currentStatus = (string) $complaint['status'];
            if (in_array($currentStatus, ['COMPLETED', 'CLOSED'], true)) {
                throw HttpException::conflict(
                    'Completed or closed complaints cannot be assigned or reassigned.'
                );
            }

            $tech = $this->users->findById($technicianId);
            if (
                $tech === null
                || (string) $tech['role'] !== 'TECHNICIAN'
                || $tech['deleted_at'] !== null
                || !(bool) ((int) $tech['is_active'])
            ) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'technician_id' => ['Selected user must be an active, non-deleted TECHNICIAN.'],
                ]);
            }

            $existingAssignment = $this->assignments->findByComplaintId($complaintId, true);
            $previousTechnicianId = $existingAssignment !== null ? (int) $existingAssignment['technician_id'] : null;

            $this->assignments->upsertAssignment($complaintId, $technicianId, $adminId, $nowUtc);

            if ($currentStatus === 'UNDER_REVIEW') {
                $this->complaints->updateStatus($complaintId, 'ASSIGNED_IN_PROGRESS');
                $this->statusHistory->record(
                    $complaintId,
                    $adminId,
                    'UNDER_REVIEW',
                    'ASSIGNED_IN_PROGRESS',
                    null,
                    $nowUtc
                );

                if ($complaint['reporter_id'] !== null) {
                    $this->notifications->notifyUser(
                        (int) $complaint['reporter_id'],
                        $complaintId,
                        'Complaint In Progress',
                        sprintf('Your complaint "%s" has been assigned to a technician.', (string) $complaint['title'])
                    );
                }
            }

            $isReassignment = $previousTechnicianId !== null;
            if ($previousTechnicianId !== $technicianId) {
                if ($isReassignment) {
                    $this->notifications->notifyUser(
                        $previousTechnicianId,
                        $complaintId,
                        'Task Unassigned',
                        sprintf('Complaint "%s" has been reassigned to another technician.', (string) $complaint['title'])
                    );
                }

                $this->notifications->notifyUser(
                    $technicianId,
                    $complaintId,
                    'New Task Assigned',
                    sprintf(
                        'You have been assigned to complaint "%s" at %s.',
                        (string) $complaint['title'],
                        (string) $complaint['location']
                    )
                );
            }

            return $isReassignment;
        }, $this->pdo);

        $updated = $this->complaints->findByIdWithRelations($complaintId);
        if ($updated === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        return [
            'complaint' => ComplaintModel::formatForApi($updated),
            'reassigned' => $reassigned,
        ];
    }

    /**
     * Retrieve paginated active assigned tasks for the authenticated Technician.
     *
     * @param array<string, mixed> $query
     * @return array{tasks: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listTechnicianTasks(int $technicianId, array $query): array
    {
        $page = $this->parsePositiveIntParam($query, 'page', 1, 1, 100000);
        $perPage = $this->parsePositiveIntParam($query, 'per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE);
        $searchRaw = $query['search'] ?? $query['keyword'] ?? null;
        $search = is_string($searchRaw) ? trim($searchRaw) : null;

        $result = $this->assignments->listActiveTasksForTechnician($technicianId, $page, $perPage, $search);
        $total = $result['total'];

        return [
            'tasks' => $result['items'],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ],
        ];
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
