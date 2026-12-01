<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Standardized JSON API response builder and emitter.
 */
final class Response
{
    private int $statusCode;

    /** @var array<string, mixed> */
    private array $payload;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(int $statusCode, array $payload, array $headers = [])
    {
        $this->statusCode = $statusCode;
        $this->payload = $payload;
        $this->headers = array_merge(
            ['Content-Type' => 'application/json; charset=utf-8'],
            $headers
        );
    }

    /**
     * Build a standardized success JSON response.
     *
     * @param array<string, mixed> $meta
     * @param array<string, string> $headers
     */
    public static function success(
        mixed $data = null,
        string $message = 'OK',
        int $statusCode = 200,
        array $meta = [],
        array $headers = []
    ): self {
        return new self(
            $statusCode,
            [
                'success' => true,
                'message' => $message,
                'data' => $data,
                'meta' => array_merge(['timestamp' => gmdate('c')], $meta),
            ],
            $headers
        );
    }

    /**
     * Build a standardized error JSON response.
     *
     * @param array<int|string, mixed> $errors
     * @param array<string, mixed> $meta
     * @param array<string, string> $headers
     */
    public static function error(
        string $message,
        int $statusCode = 400,
        array $errors = [],
        array $meta = [],
        array $headers = []
    ): self {
        return new self(
            $statusCode,
            [
                'success' => false,
                'message' => $message,
                'errors' => $errors,
                'meta' => array_merge(['timestamp' => gmdate('c')], $meta),
            ],
            $headers
        );
    }

    /**
     * Return a cloned response with an added or replaced HTTP header.
     */
    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function toJson(): string
    {
        $json = json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return '{"success":false,"message":"Failed to encode JSON response.","errors":{}}';
        }

        return $json;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }

        if ($this->statusCode === 204) {
            return;
        }

        echo $this->toJson();
    }
}
