<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\UserModel;
use App\Services\JwtService;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Verifies Bearer JWTs, validates active/non-deleted database user state,
 * and attaches canonical user attributes to the Request.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    private ?JwtService $jwtService;
    private ?UserModel $userModel;

    public function __construct(?JwtService $jwtService = null, ?UserModel $userModel = null)
    {
        $this->jwtService = $jwtService;
        $this->userModel = $userModel;
    }

    public function handle(Request $request, callable $next): Response
    {
        $token = $request->bearerToken();
        if ($token === null || trim($token) === '') {
            throw HttpException::unauthorized('Authentication required.');
        }

        $jwt = $this->jwtService ?? JwtService::fromConfig();
        $claims = $jwt->verifyAccessToken($token);

        $users = $this->userModel ?? new UserModel(Database::getConnection());
        $user = $users->findById($claims['sub']);

        if ($user === null || $user['deleted_at'] !== null || !(bool) ((int) $user['is_active'])) {
            throw HttpException::unauthorized('Account is inactive or unavailable.');
        }

        $sanitized = UserModel::sanitize($user);

        $authenticatedRequest = $request
            ->withAttribute('auth_user', $sanitized)
            ->withAttribute('auth_user_id', $sanitized['id'])
            ->withAttribute('auth_role', $sanitized['role']);

        return $next($authenticatedRequest);
    }
}
