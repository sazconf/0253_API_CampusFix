<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Routing\Router;

/**
 * CampusFix API route definitions (mounted under Config::get('app.api_prefix')).
 */
return static function (Router $router): void {
    $router->get('/health', [HealthController::class, 'check']);
};
