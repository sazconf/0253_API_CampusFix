<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AssignmentModel;
use App\Models\ComplaintModel;
use App\Models\ComplaintStatusHistoryModel;
use App\Models\CompletionReportModel;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Utils\ImageStorage;
use App\Utils\Response;
use App\Validators\Validator;
use PDO;
use Throwable;

/**
 * Coordinates Technician completion report submission, Admin review/rework, status transitions,
 * immutable status history, and authenticated private image serving.
 */
final class CompletionWorkflowService
{
    private PDO $pdo;
    private ComplaintModel $complaints;
    private AssignmentModel $assignments;
    private CompletionReportModel $reports;
    private ComplaintStatusHistoryModel $statusHistory;
    private NotificationService $notifications;
    private ComplaintService $complaintService;
    private ImageStorage $imageStorage;

    public function __construct(?PDO $pdo = null, ?ImageStorage $imageStorage = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->imageStorage = $imageStorage ?? new ImageStorage();
        $this->complaints = new ComplaintModel($this->pdo);
        $this->assignments = new AssignmentModel($this->pdo);
        $this->reports = new CompletionReportModel($this->pdo);
        $this->statusHistory = new ComplaintStatusHistoryModel($this->pdo);
        $this->notifications = new NotificationService($this->pdo);
        $this->complaintService = new ComplaintService($this->pdo, $this->imageStorage);
    }

    /**
     * Technician submits a completion report (mandatory remark + mandatory photo) without altering complaint status.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $files
     * @return array{completion_report: array<string, mixed>}
     */
    public function submitCompletionReport(int $complaintId, array $payload, array $files, int $technicianId): array
    {
        $validated = Validator::validateOrFail($payload, [
            'remark' => 'required|string|min:2|max:5000',
        ]);
        $remark = trim((string) $validated['remark']);
        if (mb_strlen($remark) < 2) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'remark' => ['The remark field must be at least 2 characters.'],
            ]);
        }

        if (
            !isset($files['photo'])
            || !is_array($files['photo'])
            || (int) ($files['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
        ) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['A completion photo is required.'],
            ]);
        }

        // Pre-validate complaint & assignment state before storing image unnecessarily
        $preComplaint = $this->complaints->findRawById($complaintId);
        if ($preComplaint === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $preAssignment = $this->assignments->findByComplaintId($complaintId);
        if ($preAssignment === null || (int) $preAssignment['technician_id'] !== $technicianId) {
            throw HttpException::forbidden('Only the currently assigned technician may submit a completion report.');
        }

        if ((string) $preComplaint['status'] !== 'ASSIGNED_IN_PROGRESS') {
            throw HttpException::conflict('Completion reports can only be submitted while the complaint is ASSIGNED_IN_PROGRESS.');
        }

        $storedPhotoPath = $this->imageStorage->store($files['photo'], 'completions');
        $nowUtc = gmdate('Y-m-d H:i:s');

        try {
            $reportId = Database::transaction(function () use (
                $complaintId,
                $technicianId,
                $storedPhotoPath,
                $remark,
                $nowUtc
            ): int {
                $complaint = $this->complaints->findRawById($complaintId, true);
                if ($complaint === null) {
                    throw HttpException::notFound('Complaint not found.');
                }

                $assignment = $this->assignments->findByComplaintId($complaintId, true);
                if ($assignment === null || (int) $assignment['technician_id'] !== $technicianId) {
                    throw HttpException::forbidden('Only the currently assigned technician may submit a completion report.');
                }

                if ((string) $complaint['status'] !== 'ASSIGNED_IN_PROGRESS') {
                    throw HttpException::conflict('Completion reports can only be submitted while the complaint is ASSIGNED_IN_PROGRESS.');
                }

                $id = $this->reports->create($complaintId, $technicianId, $storedPhotoPath, $remark, $nowUtc);

                $this->notifications->notifyActiveAdmins(
                    $complaintId,
                    'Completion Report Submitted',
                    sprintf('A completion report was submitted for complaint "%s".', (string) $complaint['title'])
                );

                return $id;
            }, $this->pdo);
        } catch (Throwable $exception) {
            $this->imageStorage->delete($storedPhotoPath);
            throw $exception;
        }

        $created = $this->reports->findById($reportId);
        if ($created === null) {
            throw HttpException::internalServerError('Failed to load created completion report.');
        }

        return [
            'completion_report' => CompletionReportModel::formatForApi($created),
        ];
    }

    /**
     * List all completion reports for an authorized complaint.
     *
     * @return array{completion_reports: array<int, array<string, mixed>>}
     */
    public function listCompletionReports(int $complaintId, int $authUserId, string $authRole): array
    {
        $complaint = $this->complaints->findByIdWithRelations($complaintId);
        if ($complaint === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $this->complaintService->assertCanViewComplaint($complaint, $authUserId, $authRole);

        return [
            'completion_reports' => $this->reports->findByComplaintId($complaintId),
        ];
    }

    /**
     * Admin requests rework on the pending completion report without altering complaint status or adding status history.
     *
     * @param array<string, mixed> $payload
     * @return array{completion_report: array<string, mixed>, complaint_status: string}
     */
    public function requestRework(int $complaintId, array $payload, int $adminId): array
    {
        $remarkSource = $payload;
        if (!array_key_exists('remark', $remarkSource) && array_key_exists('review_remark', $remarkSource)) {
            $remarkSource['remark'] = $remarkSource['review_remark'];
        }

        $validated = Validator::validateOrFail($remarkSource, [
            'remark' => 'required|string|min:2|max:5000',
        ]);
        $remark = trim((string) $validated['remark']);
        if (mb_strlen($remark) < 2) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'remark' => ['A rework remark is required.'],
            ]);
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        $reportId = Database::transaction(function () use ($complaintId, $remark, $adminId, $nowUtc): int {
            $complaint = $this->complaints->findRawById($complaintId, true);
            if ($complaint === null) {
                throw HttpException::notFound('Complaint not found.');
            }

            if ((string) $complaint['status'] !== 'ASSIGNED_IN_PROGRESS') {
                throw HttpException::conflict('Rework can only be requested while the complaint is ASSIGNED_IN_PROGRESS.');
            }

            $pendingReport = $this->reports->findLatestPendingByComplaintId($complaintId, true);
            if ($pendingReport === null) {
                throw HttpException::conflict('No pending completion report exists for rework review.');
            }

            $reportId = (int) $pendingReport['id'];
            $this->reports->updateReview($reportId, 'REWORK_REQUESTED', $remark, $adminId, $nowUtc);

            $assignment = $this->assignments->findByComplaintId($complaintId, true);
            if ($assignment !== null) {
                $this->notifications->notifyUser(
                    (int) $assignment['technician_id'],
                    $complaintId,
                    'Rework Requested',
                    sprintf('Rework requested for complaint "%s": %s', (string) $complaint['title'], $remark)
                );
            }

            return $reportId;
        }, $this->pdo);

        $updatedReport = $this->reports->findById($reportId);
        if ($updatedReport === null) {
            throw HttpException::internalServerError('Failed to retrieve updated completion report.');
        }

        return [
            'completion_report' => CompletionReportModel::formatForApi($updatedReport),
            'complaint_status' => 'ASSIGNED_IN_PROGRESS',
        ];
    }

    /**
     * Admin reviews completion / closes complaint enforcing valid transitions, terminal immutability,
     * mandatory completion reports, mandatory closure remarks, history logging, and Reporter notification.
     *
     * @param array<string, mixed> $payload
     * @return array{complaint: array<string, mixed>}
     */
    public function updateComplaintStatus(int $complaintId, array $payload, int $adminId): array
    {
        $validated = Validator::validateOrFail($payload, [
            'status' => 'required|string|in:UNDER_REVIEW,ASSIGNED_IN_PROGRESS,COMPLETED,CLOSED',
            'remark' => 'optional|nullable|string|max:5000',
            'admin_closure_remark' => 'optional|nullable|string|max:5000',
        ]);

        $targetStatus = (string) $validated['status'];
        $rawRemark = $validated['remark'] ?? ($validated['admin_closure_remark'] ?? null);
        $cleanRemark = is_string($rawRemark) ? trim($rawRemark) : null;
        if ($cleanRemark === '') {
            $cleanRemark = null;
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        Database::transaction(function () use ($complaintId, $targetStatus, $cleanRemark, $adminId, $nowUtc): void {
            $complaint = $this->complaints->findRawById($complaintId, true);
            if ($complaint === null) {
                throw HttpException::notFound('Complaint not found.');
            }

            $currentStatus = (string) $complaint['status'];
            if (in_array($currentStatus, ['COMPLETED', 'CLOSED'], true)) {
                throw HttpException::conflict('Completed or closed complaints are terminal and cannot be modified.');
            }

            if ($targetStatus === $currentStatus) {
                throw HttpException::conflict("Complaint is already in status {$targetStatus}.");
            }

            if ($targetStatus === 'UNDER_REVIEW' || $targetStatus === 'ASSIGNED_IN_PROGRESS') {
                throw HttpException::conflict(
                    $targetStatus === 'ASSIGNED_IN_PROGRESS'
                        ? 'Use the technician assignment endpoint to transition UNDER_REVIEW to ASSIGNED_IN_PROGRESS.'
                        : 'Complaints cannot transition back to UNDER_REVIEW.'
                );
            }

            if ($targetStatus === 'COMPLETED') {
                if ($currentStatus !== 'ASSIGNED_IN_PROGRESS') {
                    throw HttpException::conflict('Only complaints in ASSIGNED_IN_PROGRESS can be marked COMPLETED.');
                }

                $pendingReport = $this->reports->findLatestPendingByComplaintId($complaintId, true);
                if ($pendingReport === null) {
                    throw HttpException::conflict('A pending completion report is required before marking a complaint COMPLETED.');
                }

                $this->reports->updateReview(
                    (int) $pendingReport['id'],
                    'APPROVED',
                    $cleanRemark,
                    $adminId,
                    $nowUtc
                );

                $this->complaints->updateStatus($complaintId, 'COMPLETED');
                $this->statusHistory->record($complaintId, $adminId, $currentStatus, 'COMPLETED', $cleanRemark, $nowUtc);

                if ($complaint['reporter_id'] !== null) {
                    $this->notifications->notifyUser(
                        (int) $complaint['reporter_id'],
                        $complaintId,
                        'Complaint Completed',
                        sprintf('Your complaint "%s" has been marked COMPLETED.', (string) $complaint['title'])
                    );
                }
                return;
            }

            // Target status is CLOSED (allowed from UNDER_REVIEW or ASSIGNED_IN_PROGRESS)
            if ($cleanRemark === null) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'remark' => ['A non-empty closure remark is required when closing a complaint.'],
                ]);
            }

            $this->complaints->updateStatus($complaintId, 'CLOSED', $cleanRemark, true);
            $this->statusHistory->record($complaintId, $adminId, $currentStatus, 'CLOSED', $cleanRemark, $nowUtc);

            if ($complaint['reporter_id'] !== null) {
                $this->notifications->notifyUser(
                    (int) $complaint['reporter_id'],
                    $complaintId,
                    'Complaint Closed',
                    sprintf('Your complaint "%s" has been closed: %s', (string) $complaint['title'], $cleanRemark)
                );
            }
        }, $this->pdo);

        $refreshed = $this->complaints->findByIdWithRelations($complaintId);
        if ($refreshed === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $reports = $this->reports->findByComplaintId($complaintId);

        return [
            'complaint' => ComplaintModel::formatForApi($refreshed, $reports),
        ];
    }

    /**
     * Retrieve immutable chronological status history for an authorized complaint.
     *
     * @return array{history: array<int, array<string, mixed>>}
     */
    public function getComplaintHistory(int $complaintId, int $authUserId, string $authRole): array
    {
        $complaint = $this->complaints->findByIdWithRelations($complaintId);
        if ($complaint === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $this->complaintService->assertCanViewComplaint($complaint, $authUserId, $authRole);

        return [
            'history' => $this->statusHistory->findByComplaintId($complaintId),
        ];
    }

    /**
     * Authorize and stream the complaint's private uploaded photo.
     */
    public function serveComplaintPhoto(int $complaintId, int $authUserId, string $authRole): Response
    {
        $complaint = $this->complaints->findByIdWithRelations($complaintId);
        if ($complaint === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $this->complaintService->assertCanViewComplaint($complaint, $authUserId, $authRole);

        $relativePath = is_string($complaint['photo_path'] ?? null) ? $complaint['photo_path'] : '';
        return $this->streamPrivateImage($relativePath, 'Complaint photo not found.');
    }

    /**
     * Authorize and stream a completion report's private uploaded photo.
     */
    public function serveCompletionReportPhoto(int $reportId, int $authUserId, string $authRole): Response
    {
        $report = $this->reports->findById($reportId);
        if ($report === null) {
            throw HttpException::notFound('Completion report not found.');
        }

        $complaint = $this->complaints->findByIdWithRelations((int) $report['complaint_id']);
        if ($complaint === null) {
            throw HttpException::notFound('Complaint not found.');
        }

        $this->complaintService->assertCanViewComplaint($complaint, $authUserId, $authRole);

        $relativePath = is_string($report['photo_path'] ?? null) ? $report['photo_path'] : '';
        return $this->streamPrivateImage($relativePath, 'Completion report photo not found.');
    }

    private function streamPrivateImage(string $relativePath, string $notFoundMessage): Response
    {
        $safePath = $this->imageStorage->resolveSafePath($relativePath);
        if ($safePath === null) {
            throw HttpException::notFound($notFoundMessage);
        }

        $bytes = @file_get_contents($safePath);
        if ($bytes === false) {
            throw HttpException::notFound($notFoundMessage);
        }

        $mimeType = $this->imageStorage->detectMimeType($safePath);

        return Response::binary($bytes, $mimeType, basename($safePath));
    }
}
