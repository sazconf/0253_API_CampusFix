<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Config;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Handles CORS headers and OPTIONS preflight responses cleanly without bypassing authorization.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    private const ALLOWED_METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    private const ALLOWED_HEADERS = 'Content-Type, Authorization, X-Requested-With';

    /** @var string[] */
    private array $allowedOrigins;

    /**
     * @param string[]|null $allowedOrigins
     */
    public function __construct(?array $allowedOrigins = null)
    {
        if ($allowedOrigins === null) {
            $configured = Config::get('cors.allowed_origins', ['*']);
            $allowedOrigins = is_array($configured) ? $configured : ['*'];
        }

        $this->allowedOrigins = array_values(array_filter(
            array_map(static fn (mixed $origin): string => trim((string) $origin), $allowedOrigins),
            static fn (string $origin): bool => $origin !== ''
        ));

        if ($this->allowedOrigins === []) {
            $this->allowedOrigins = ['*'];
        }
    }

    public function handle(Request $request, callable $next): Response
    {
        if ($request->method() === 'OPTIONS') {
            return $this->applyHeaders(new Response(204, []), $request)
                ->withHeader('Access-Control-Max-Age', '86400');
        }

        $response = $next($request);

        return $this->applyHeaders($response, $request);
    }

    /**
     * Attach configured CORS headers to any outgoing Response (including exception responses).
     */
    public function applyHeaders(Response $response, ?Request $request = null): Response
    {
        $requestOrigin = $request?->header('Origin');
        $allowAll = in_array('*', $this->allowedOrigins, true);

        if ($allowAll) {
            $response = $response->withHeader('Access-Control-Allow-Origin', '*');
        } else {
            if ($requestOrigin !== null && in_array($requestOrigin, $this->allowedOrigins, true)) {
                $response = $response->withHeader('Access-Control-Allow-Origin', $requestOrigin);
            } elseif (isset($this->allowedOrigins[0])) {
                $response = $response->withHeader('Access-Control-Allow-Origin', $this->allowedOrigins[0]);
            }
            $response = $response->withHeader('Vary', 'Origin');
        }

        return $response
            ->withHeader('Access-Control-Allow-Methods', self::ALLOWED_METHODS)
            ->withHeader('Access-Control-Allow-Headers', self::ALLOWED_HEADERS);
    }
}
