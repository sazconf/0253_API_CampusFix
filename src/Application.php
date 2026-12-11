<?php

declare(strict_types=1);

namespace App;

use App\Middleware\CorsMiddleware;
use App\Middleware\MiddlewarePipeline;
use App\Routing\Router;
use App\Utils\Config;
use App\Utils\Env;
use App\Utils\ErrorHandler;
use App\Utils\Logger;
use App\Utils\Request;
use App\Utils\Response;
use RuntimeException;
use Throwable;

/**
 * Core CampusFix API bootstrap, middleware execution, and router dispatcher.
 */
final class Application
{
    private string $basePath;
    private Logger $logger;
    private Router $router;
    private CorsMiddleware $corsMiddleware;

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
        $this->corsMiddleware = new CorsMiddleware();
        $this->router = new Router();

        $this->loadRoutes();
    }

    public function registerErrorHandlers(): void
    {
        ErrorHandler::register((bool) Config::get('app.debug', false), $this->logger);
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $request): Response
    {
        try {
            $pipeline = new MiddlewarePipeline([$this->corsMiddleware]);

            return $pipeline->process(
                $request,
                fn (Request $currentRequest): Response => $this->router->dispatch($currentRequest)
            );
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

        return $this->corsMiddleware->applyHeaders($response, $request);
    }

    private function loadRoutes(): void
    {
        $routesPath = $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
        if (!is_file($routesPath)) {
            throw new RuntimeException("API routes file not found: {$routesPath}");
        }

        $registrar = require $routesPath;
        if (!is_callable($registrar)) {
            throw new RuntimeException("API routes file must return a callable registrar: {$routesPath}");
        }

        $apiPrefix = '/' . trim((string) Config::get('app.api_prefix', '/api/v1'), '/');
        $this->router->group($apiPrefix, $registrar);
    }
}
