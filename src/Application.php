<?php

declare(strict_types=1);

namespace App;

use App\Controllers\HealthController;
use App\Utils\Config;
use App\Utils\Env;
use App\Utils\ErrorHandler;
use App\Utils\HttpException;
use App\Utils\Logger;
use App\Utils\Request;
use App\Utils\Response;
use Throwable;

/**
 * Core CampusFix API bootstrap and request dispatcher.
 */
final class Application
{
    private string $basePath;
    private Logger $logger;

    public function __construct(string $basePath, bool $overrideEnv = false)
    {
        $this->basePath = rtrim($basePath, '/\\');

        Env::load($this->basePath, $overrideEnv);
        Config::load($this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

        $timezone = (string) Config::get('app.timezone', 'Asia/Jakarta');
        if ($timezone !== '') {
            date_default_timezone_set($timezone);
        }

        $this->logger = new Logger(
            $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log'
        );
    }

    public function registerErrorHandlers(): void
    {
        ErrorHandler::register((bool) Config::get('app.debug', false), $this->logger);
    }

    public function handle(Request $request): Response
    {
        try {
            if ($request->method() === 'OPTIONS') {
                return $this->withCorsHeaders(new Response(204, []), $request);
            }

            $response = $this->dispatch($request);
            return $this->withCorsHeaders($response, $request);
        } catch (Throwable $exception) {
            return $this->handleException($exception, $request);
        }
    }

    public function handleException(Throwable $exception, ?Request $request = null): Response
    {
        $response = ErrorHandler::handleException(
            $exception,
            (bool) Config::get('app.debug', false),
            $this->logger
        );

        return $this->withCorsHeaders($response, $request);
    }

    private function dispatch(Request $request): Response
    {
        $apiPrefix = rtrim((string) Config::get('app.api_prefix', '/api/v1'), '/');
        $healthPath = $apiPrefix . '/health';

        if ($request->path() === $healthPath) {
            if ($request->method() !== 'GET') {
                throw HttpException::methodNotAllowed(
                    'Method not allowed for health endpoint.',
                    ['GET']
                );
            }

            return (new HealthController())->check($request);
        }

        throw HttpException::notFound('Endpoint not found.');
    }

    private function withCorsHeaders(Response $response, ?Request $request = null): Response
    {
        $allowedOrigins = (array) Config::get('cors.allowed_origins', ['*']);
        $requestOrigin = $request?->header('Origin');

        $allowOrigin = '*';
        if (!in_array('*', $allowedOrigins, true)) {
            if ($requestOrigin !== null && in_array($requestOrigin, $allowedOrigins, true)) {
                $allowOrigin = $requestOrigin;
            } else {
                $allowOrigin = (string) ($allowedOrigins[0] ?? '*');
            }
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $allowOrigin)
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
    }
}
