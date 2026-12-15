<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\ComplaintService;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles complaint listing, submission, detail view, Admin editing, and Admin hard deletion.
 */
final class ComplaintController
{
    private ComplaintService $complaints;

    public function __construct(?ComplaintService $complaints = null)
    {
        $this->complaints = $complaints ?? new ComplaintService();
    }

    public function index(Request $request): Response
    {
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $result = $this->complaints->listComplaints($request->query(), $userId, $role);

        return Response::success(
            $result['complaints'],
            'Complaints retrieved successfully.',
            200,
            ['pagination' => $result['pagination']]
        );
    }

    public function store(Request $request): Response
    {
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $data = $this->complaints->createComplaint($request->body(), $request->files(), $userId, $role);

        return Response::success($data, 'Complaint submitted successfully.', 201);
    }

    public function show(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $userId = (int) $request->attribute('auth_user_id');
        $role = (string) $request->attribute('auth_role');

        $data = $this->complaints->getComplaint($complaintId, $userId, $role);

        return Response::success($data, 'Complaint retrieved successfully.', 200);
    }

    public function update(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $data = $this->complaints->updateComplaint($complaintId, $request->body());

        return Response::success($data, 'Complaint updated successfully.', 200);
    }

    public function destroy(Request $request): Response
    {
        $complaintId = $this->extractId($request);
        $data = $this->complaints->deleteComplaint($complaintId);

        return Response::success($data, 'Complaint permanently deleted.', 200);
    }

    private function extractId(Request $request): int
    {
        $raw = $request->routeParam('id');
        if ($raw === null || preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            throw HttpException::badRequest('Invalid complaint ID parameter.');
        }

        return (int) $raw;
    }
}
