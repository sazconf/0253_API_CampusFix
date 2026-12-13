<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles authentication HTTP endpoints.
 */
final class AuthController
{
    private AuthService $authService;

    public function __construct(?AuthService $authService = null)
    {
        $this->authService = $authService ?? new AuthService();
    }

    public function register(Request $request): Response
    {
        $data = $this->authService->register($request->body());

        return Response::success($data, 'Reporter account registered successfully.', 201);
    }

    public function login(Request $request): Response
    {
        $data = $this->authService->login($request->body());

        return Response::success($data, 'Login successful.', 200);
    }
}
