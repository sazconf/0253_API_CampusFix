<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\UserService;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles Admin-only user management endpoints for REPORTER and TECHNICIAN accounts.
 */
final class UserController
{
    private UserService $userService;

    public function __construct(?UserService $userService = null)
    {
        $this->userService = $userService ?? new UserService();
    }

    public function index(Request $request): Response
    {
        $result = $this->userService->listUsers($request->query());

        return Response::success(
            $result['users'],
            'Users retrieved successfully.',
            200,
            ['pagination' => $result['pagination']]
        );
    }

    public function store(Request $request): Response
    {
        $data = $this->userService->createUser($request->body());

        return Response::success($data, 'User account created successfully.', 201);
    }

    public function show(Request $request): Response
    {
        $userId = $this->extractUserId($request);
        $data = $this->userService->getUser($userId);

        return Response::success($data, 'User retrieved successfully.', 200);
    }

    public function update(Request $request): Response
    {
        $userId = $this->extractUserId($request);
        $data = $this->userService->updateUser($userId, $request->body());

        return Response::success($data, 'User account updated successfully.', 200);
    }

    public function updateStatus(Request $request): Response
    {
        $userId = $this->extractUserId($request);
        $data = $this->userService->updateUserStatus($userId, $request->body());

        return Response::success($data, 'User account status updated successfully.', 200);
    }

    public function destroy(Request $request): Response
    {
        $userId = $this->extractUserId($request);
        $data = $this->userService->softDeleteUser($userId);

        return Response::success($data, 'User account soft-deleted successfully.', 200);
    }

    private function extractUserId(Request $request): int
    {
        $raw = $request->routeParam('id');
        if ($raw === null || preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            throw HttpException::badRequest('Invalid user ID parameter.');
        }

        return (int) $raw;
    }
}
