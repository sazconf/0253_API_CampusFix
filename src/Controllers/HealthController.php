<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Utils\Config;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Provides basic service liveness and configuration sanity metadata.
 */
final class HealthController
{
    public function check(Request $request): Response
    {
        return Response::success([
            'status' => 'ok',
            'service' => Config::get('app.name', 'CampusFix API'),
            'environment' => Config::get('app.env', 'local'),
            'api_version' => 'v1',
            'base_url' => Config::get('app.url', 'http://campusfix-api.local') . Config::get('app.api_prefix', '/api/v1'),
            'php_version' => PHP_VERSION,
            'timezone' => date_default_timezone_get(),
        ], 'CampusFix API is healthy.');
    }
}
