<?php

declare(strict_types=1);

namespace App\Routing;

use App\Middleware\MiddlewareInterface;
use App\Middleware\MiddlewarePipeline;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;
use InvalidArgumentException;
use RuntimeException;

/**
 * Lightweight modular HTTP router with parameter extraction, route groups, and middleware pipelines.
 */
final class Router
{
    private const SUPPORTED_METHODS = ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'];

    /**
     * @var array<int, array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     paramNames: string[],
     *     hasParams: bool,
     *     handler: callable|array{0: class-string|object, 1: string},
     *     middleware: MiddlewareInterface[]
     * }>
     */
    private array $routes = [];

    /** @var MiddlewareInterface[] */
    private array $globalMiddleware = [];

    private string $groupPrefix = '';

    /** @var MiddlewareInterface[] */
    private array $groupMiddleware = [];

    public function addGlobalMiddleware(MiddlewareInterface $middleware): self
    {
        $this->globalMiddleware[] = $middleware;
        return $this;
    }

    /**
     * Register a group of routes sharing a URI prefix and/or middleware stack.
     *
     * @param callable(Router): void $callback
     * @param MiddlewareInterface[] $middleware
     */
    public function group(string $prefix, callable $callback, array $middleware = []): self
    {
        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->groupPrefix = self::joinPaths($previousPrefix, $prefix);
        $this->groupMiddleware = array_merge(
            $previousMiddleware,
            MiddlewarePipeline::validateList($middleware)
        );

        try {
            $callback($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }

        return $this;
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function get(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('GET', $pattern, $handler, $middleware);
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function post(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('POST', $pattern, $handler, $middleware);
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function patch(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('PATCH', $pattern, $handler, $middleware);
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function put(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('PUT', $pattern, $handler, $middleware);
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function delete(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('DELETE', $pattern, $handler, $middleware);
    }

    /**
     * Register a route for one supported HTTP method.
     *
     * @param callable|array{0: class-string|object, 1: string} $handler
     * @param MiddlewareInterface[] $middleware
     */
    public function addRoute(string $method, string $pattern, callable|array $handler, array $middleware = []): self
    {
        $normalizedMethod = strtoupper(trim($method));
        if (!in_array($normalizedMethod, self::SUPPORTED_METHODS, true)) {
            throw new InvalidArgumentException("Unsupported route HTTP method: {$method}");
        }

        $fullPattern = self::joinPaths($this->groupPrefix, $pattern);
        $compiled = self::compilePattern($fullPattern);
        $routeMiddleware = array_merge(
            $this->groupMiddleware,
            MiddlewarePipeline::validateList($middleware)
        );

        $this->routes[] = [
            'method' => $normalizedMethod,
            'pattern' => $fullPattern,
            'regex' => $compiled['regex'],
            'paramNames' => $compiled['paramNames'],
            'hasParams' => $compiled['paramNames'] !== [],
            'handler' => $handler,
            'middleware' => $routeMiddleware,
        ];

        return $this;
    }

    /**
     * Return registered routes for diagnostics or verification.
     *
     * @return array<int, array{method: string, pattern: string, param_names: string[]}>
     */
    public function routes(): array
    {
        return array_map(
            static fn (array $route): array => [
                'method' => $route['method'],
                'pattern' => $route['pattern'],
                'param_names' => $route['paramNames'],
            ],
            $this->routes
        );
    }

    /**
     * Resolve the incoming request against registered routes and execute middleware + handler.
     */
    public function dispatch(Request $request): Response
    {
        $resolved = $this->resolve($request->method(), $request->path());
        $route = $resolved['route'];
        $params = $resolved['params'];

        $routedRequest = $request->withRouteParams($params);
        $pipeline = new MiddlewarePipeline(
            array_merge($this->globalMiddleware, $route['middleware'])
        );

        return $pipeline->process(
            $routedRequest,
            fn (Request $currentRequest): Response => $this->invokeHandler($route['handler'], $currentRequest)
        );
    }

    /**
     * Match path once per registered route and distinguish 404 from 405 Method Not Allowed.
     *
     * @return array{
     *     route: array{
     *         method: string,
     *         pattern: string,
     *         regex: string,
     *         paramNames: string[],
     *         hasParams: bool,
     *         handler: callable|array{0: class-string|object, 1: string},
     *         middleware: MiddlewareInterface[]
     *     },
     *     params: array<string, string>
     * }
     */
    private function resolve(string $method, string $path): array
    {
        $normalizedPath = self::normalizePath($path);
        $allowedMethods = [];
        $candidates = [];

        foreach ($this->routes as $route) {
            $params = self::matchPath($route['regex'], $route['paramNames'], $normalizedPath);
            if ($params === null) {
                continue;
            }

            $allowedMethods[] = $route['method'];
            if ($route['method'] === $method) {
                $candidates[] = [
                    'route' => $route,
                    'params' => $params,
                ];
            }
        }

        if ($allowedMethods === []) {
            throw HttpException::notFound('Endpoint not found.');
        }

        if ($candidates === []) {
            $uniqueAllowed = array_values(array_unique($allowedMethods));
            throw HttpException::methodNotAllowed(
                sprintf('Method %s is not allowed for this endpoint.', $method),
                $uniqueAllowed
            );
        }

        // Prefer static routes over parameterized routes, then fewer parameters.
        usort(
            $candidates,
            static function (array $a, array $b): int {
                if ($a['route']['hasParams'] !== $b['route']['hasParams']) {
                    return $a['route']['hasParams'] ? 1 : -1;
                }

                return count($a['route']['paramNames']) <=> count($b['route']['paramNames']);
            }
        );

        return $candidates[0];
    }

    /**
     * @param callable|array{0: class-string|object, 1: string} $handler
     */
    private function invokeHandler(callable|array $handler, Request $request): Response
    {
        if (is_array($handler)) {
            if (count($handler) !== 2) {
                throw new RuntimeException('Invalid route controller handler definition.');
            }

            [$target, $methodName] = $handler;
            $instance = is_string($target) ? $this->instantiateController($target) : $target;

            if (!is_object($instance) || !method_exists($instance, $methodName)) {
                throw new RuntimeException(sprintf('Controller method "%s" does not exist.', (string) $methodName));
            }

            $response = $instance->{$methodName}($request);
        } else {
            $response = $handler($request);
        }

        if (!$response instanceof Response) {
            throw new RuntimeException('Route handler must return an instance of App\\Utils\\Response.');
        }

        return $response;
    }

    private function instantiateController(string $controllerClass): object
    {
        if (!class_exists($controllerClass)) {
            throw new RuntimeException("Controller class not found: {$controllerClass}");
        }

        return new $controllerClass();
    }

    private static function joinPaths(string $prefix, string $pattern): string
    {
        $cleanPrefix = trim($prefix, '/');
        $cleanPattern = trim($pattern, '/');

        if ($cleanPrefix === '' && $cleanPattern === '') {
            return '/';
        }

        if ($cleanPrefix === '') {
            return '/' . $cleanPattern;
        }

        if ($cleanPattern === '') {
            return '/' . $cleanPrefix;
        }

        return '/' . $cleanPrefix . '/' . $cleanPattern;
    }

    private static function normalizePath(string $path): string
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * @return array{regex: string, paramNames: string[]}
     */
    private static function compilePattern(string $pattern): array
    {
        if ($pattern === '/') {
            return [
                'regex' => '#^/$#',
                'paramNames' => [],
            ];
        }

        $segments = explode('/', ltrim($pattern, '/'));
        $paramNames = [];
        $regexParts = [];

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $segment, $matches) === 1) {
                $paramName = $matches[1];
                if (in_array($paramName, $paramNames, true)) {
                    throw new InvalidArgumentException("Duplicate route parameter \"{{$paramName}}\" in pattern: {$pattern}");
                }
                $paramNames[] = $paramName;
                $regexParts[] = '(?P<' . $paramName . '>[^/]+)';
            } else {
                $regexParts[] = preg_quote($segment, '#');
            }
        }

        return [
            'regex' => '#^/' . implode('/', $regexParts) . '$#',
            'paramNames' => $paramNames,
        ];
    }

    /**
     * @param string[] $paramNames
     * @return array<string, string>|null
     */
    private static function matchPath(string $regex, array $paramNames, string $normalizedPath): ?array
    {
        if (preg_match($regex, $normalizedPath, $matches) !== 1) {
            return null;
        }

        $params = [];
        foreach ($paramNames as $name) {
            $params[$name] = rawurldecode((string) ($matches[$name] ?? ''));
        }

        return $params;
    }
}
