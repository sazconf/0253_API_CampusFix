<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Middleware\AuthMiddleware;
use App\Routing\Router;

/**
 * CampusFix API route definitions (mounted under Config::get('app.api_prefix')).
 */
return static function (Router $router): void {
    $router->get('/health', [HealthController::class, 'check']);

    $router->group('/auth', static function (Router $auth): void {
        $auth->post('/register', [AuthController::class, 'register']);
        $auth->post('/login', [AuthController::class, 'login']);
        $auth->post('/refresh', [AuthController::class, 'refresh']);
        $auth->post('/logout', [AuthController::class, 'logout'], [new AuthMiddleware()]);
    });
};
