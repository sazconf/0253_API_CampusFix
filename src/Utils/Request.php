<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Encapsulates an incoming HTTP request (method, normalized path, query, body, headers, files).
 */
final class Request
{
    private string $method;
    private string $uri;
    private string $path;

    /** @var array<string, mixed> */
    private array $query;

    /** @var array<string, mixed> */
    private array $body;

    /** @var array<string, string> */
    private array $headers;

    /** @var array<string, mixed> */
    private array $files;

    /** @var array<string, string> */
    private array $routeParams = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, mixed> $files
     */
    private function __construct(
        string $method,
        string $uri,
        array $query = [],
        array $body = [],
        array $headers = [],
        array $files = []
    ) {
        $this->method = strtoupper($method);
        $this->uri = $uri;
        $this->path = self::normalizePath($uri);
        $this->query = self::mergeUriQuery($uri, $query);
        $this->body = $body;
        $this->headers = self::normalizeHeaders($headers);
        $this->files = $files;
    }

    /**
     * Capture the current PHP SAPI HTTP request.
     */
    public static function capture(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $headers = self::extractServerHeaders();
        $contentType = strtolower($headers['content-type'] ?? '');

        $rawBody = file_get_contents('php://input');
        $body = self::parseBody($rawBody === false ? '' : $rawBody, $contentType, $_POST);

        return new self($method, $uri, $_GET, $body, $headers, $_FILES);
    }

    /**
     * Create a synthetic Request instance (for testing and internal dispatch).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, mixed> $files
     */
    public static function create(
        string $method,
        string $uri,
        array $query = [],
        array $body = [],
        array $headers = [],
        array $files = []
    ): self {
        return new self($method, $uri, $query, $body, $headers, $files);
    }

    /**
     * Create a synthetic Request from a raw body string (useful for testing JSON parsing).
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    public static function createFromRaw(
        string $method,
        string $uri,
        string $rawBody,
        array $headers = [],
        array $query = []
    ): self {
        $normalizedHeaders = self::normalizeHeaders($headers);
        $contentType = strtolower($normalizedHeaders['content-type'] ?? '');
        $body = self::parseBody($rawBody, $contentType, []);

        return new self($method, $uri, $query, $body, $normalizedHeaders, []);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function uri(): string
    {
        return $this->uri;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }

        return $this->query[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function body(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->body;
        }

        return $this->body[$key] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $authorization = $this->header('Authorization');
        if ($authorization === null) {
            return null;
        }

        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authorization, $matches) === 1) {
            $token = trim($matches[1]);
            return $token !== '' ? $token : null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Return a cloned Request populated with matched route parameters.
     *
     * @param array<string, string> $params
     */
    public function withRouteParams(array $params): self
    {
        $clone = clone $this;
        $clone->routeParams = $params;
        return $clone;
    }

    /**
     * @return array<string, string>
     */
    public function routeParams(): array
    {
        return $this->routeParams;
    }

    public function routeParam(string $name, ?string $default = null): ?string
    {
        return $this->routeParams[$name] ?? $default;
    }

    /**
     * Return a cloned Request carrying an attached middleware/request attribute.
     */
    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * @param array<string, mixed> $explicitQuery
     * @return array<string, mixed>
     */
    private static function mergeUriQuery(string $uri, array $explicitQuery): array
    {
        $queryString = parse_url($uri, PHP_URL_QUERY);
        if (!is_string($queryString) || $queryString === '') {
            return $explicitQuery;
        }

        $parsed = [];
        parse_str($queryString, $parsed);

        return array_merge($parsed, $explicitQuery);
    }

    private static function normalizePath(string $uri): string
    {
        $parsedPath = parse_url($uri, PHP_URL_PATH);
        $path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
        $path = '/' . ltrim($path, '/');

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = trim((string) $value);
        }

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    private static function extractServerHeaders(): array
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $name => $value) {
                    $headers[strtolower((string) $name)] = trim((string) $value);
                }
            }
        }

        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] ??= trim($value);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] ??= trim($value);
            }
        }

        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = trim((string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $fallbackPost
     * @return array<string, mixed>
     */
    private static function parseBody(string $rawBody, string $contentType, array $fallbackPost): array
    {
        if (str_contains($contentType, 'application/json')) {
            if (trim($rawBody) === '') {
                return [];
            }

            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                throw HttpException::badRequest('Invalid JSON request payload.');
            }

            return $decoded;
        }

        if ($fallbackPost !== []) {
            return $fallbackPost;
        }

        if (str_contains($contentType, 'application/x-www-form-urlencoded') && trim($rawBody) !== '') {
            $parsed = [];
            parse_str($rawBody, $parsed);
            return $parsed;
        }

        return [];
    }
}
