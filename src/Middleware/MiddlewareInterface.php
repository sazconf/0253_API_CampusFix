<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Request;
use App\Utils\Response;

/**
 * Contract for HTTP middleware executed around route handlers.
 */
interface MiddlewareInterface
{
    /**
     * Process an incoming request and either delegate to $next($request) or return a Response.
     *
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response;
}
