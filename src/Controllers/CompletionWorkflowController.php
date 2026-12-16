<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\CompletionWorkflowService;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles Technician completion reports, Admin review/rework/status transitions,
 * immutable complaint history, and authenticated private image serving.
 */
final class CompletionWorkflowController
{
    private CompletionWorkflowService $workflow;

    public function __construct(?CompletionWorkflowService $workflow = null)
    {
        $this->workflow = $workflow ?? new CompletionWorkflowService();
    }

    public function submitReport(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $technicianId = (int) $request->attribute('auth_user_id');

        $data = $this->workflow->submitCompletionReport(
            $complaintId,
            $request->body(),
            $request->files(),
            $technicianId
        );

        return Response::success($data, 'Completion report submitted successfully.', 201);
    }

    public function listReports(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $data = $this->workflow->listCompletionReports($complaintId, $userId, $role);

        return Response::success($data['completion_reports'], 'Completion reports retrieved successfully.', 200);
    }

    public function requestRework(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $adminId = (int) $request->attribute('auth_user_id');

        $data = $this->workflow->requestRework($complaintId, $request->body(), $adminId);

        return Response::success($data, 'Rework requested successfully.', 200);
    }

    public function updateStatus(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $adminId = (int) $request->attribute('auth_user_id');

        $data = $this->workflow->updateComplaintStatus($complaintId, $request->body(), $adminId);

        return Response::success($data, 'Complaint status updated successfully.', 200);
    }

    public function history(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $data = $this->workflow->getComplaintHistory($complaintId, $userId, $role);

        return Response::success($data['history'], 'Complaint status history retrieved successfully.', 200);
    }

    public function complaintPhoto(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        return $this->workflow->serveComplaintPhoto($complaintId, $userId, $role);
    }

    public function completionReportPhoto(Request $request): Response
    {
        $reportId = $this->extractId($request);
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        return $this->workflow->serveCompletionReportPhoto($reportId, $userId, $role);
    }

    private function extractId(Request $request): int
    {
        $raw = $request->routeParam('id');
        if ($raw === null || preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            throw HttpException::badRequest('Invalid resource ID parameter.');
        }

        return (int) $raw;
    }
}
