<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AssignmentService;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles Admin complaint assignment/reassignment and Technician active task listing.
 */
final class AssignmentController
{
    private AssignmentService $assignments;

    public function __construct(?AssignmentService $assignments = null)
    {
        $this->assignments = $assignments ?? new AssignmentService();
    }

    public function assign(Request $request): Response
    {
        $rawId = $request->routeParam('id');
        if ($rawId === null || preg_match('/^[1-9]\d*$/', $rawId) !== 1) {
            throw HttpException::badRequest('Invalid complaint ID parameter.');
        }

        $adminId = (int) $request->attribute('auth_user_id');
        $data = $this->assignments->assignTechnician((int) $rawId, $request->body(), $adminId);
        $message = $data['reassigned']
            ? 'Complaint reassigned to technician successfully.'
            : 'Technician assigned to complaint successfully.';

        return Response::success($data, $message, 200);
    }

    public function tasks(Request $request): Response
    {
        $technicianId = (int) $request->attribute('auth_user_id');
        $result = $this->assignments->listTechnicianTasks($technicianId, $request->query());

        return Response::success(
            $result['tasks'],
            'Assigned tasks retrieved successfully.',
            200,
            ['pagination' => $result['pagination']]
        );
    }
}
