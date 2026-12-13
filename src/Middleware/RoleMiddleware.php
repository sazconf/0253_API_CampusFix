<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;
use InvalidArgumentException;

/**
 * Enforces canonical database role authorization on routes behind AuthMiddleware.
 */
final class RoleMiddleware implements MiddlewareInterface
{
    private const CANONICAL_ROLES = ['REPORTER', 'ADMIN', 'TECHNICIAN'];

    /** @var string[] */
    private array $allowedRoles;

    /**
     * @param string[] $allowedRoles
     */
    public function __construct(array $allowedRoles)
    {
        if ($allowedRoles === []) {
            throw new InvalidArgumentException('RoleMiddleware requires at least one allowed role.');
        }

        $normalized = [];
        foreach ($allowedRoles as $role) {
            if (!is_string($role)) {
                throw new InvalidArgumentException('Allowed role names must be strings.');
            }
            $upper = strtoupper(trim($role));
            if (!in_array($upper, self::CANONICAL_ROLES, true)) {
                throw new InvalidArgumentException("Invalid role supplied to RoleMiddleware: {$role}");
            }
            $normalized[] = $upper;
        }

        $this->allowedRoles = array_values(array_unique($normalized));
    }

    public function handle(Request $request, callable $next): Response
    {
        $authUser = $request->attribute('auth_user');
        $authRole = $request->attribute('auth_role');

        if (!is_array($authUser) || !is_string($authRole) || $authRole === '') {
            throw HttpException::unauthorized('Authentication required.');
        }

        if (!in_array($authRole, $this->allowedRoles, true)) {
            throw HttpException::forbidden('Forbidden: you do not have permission to access this resource.');
        }

        return $next($request);
    }
}
