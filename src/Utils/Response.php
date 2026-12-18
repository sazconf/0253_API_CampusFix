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

    private ?string $rawBody = null;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(int $statusCode, array $payload, array $headers = [], ?string $rawBody = null)
    {
        $this->statusCode = $statusCode;
        $this->payload = $payload;
        $this->rawBody = $rawBody;
        $this->headers = $rawBody !== null
            ? $headers
            : array_merge([
                'Content-Type' => 'application/json; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
            ], $headers);
    }

    /**
     * Build a binary file download/inline streaming response for authenticated private images.
     *
     * @param array<string, string> $headers
     */
    public static function binary(
        string $content,
        string $contentType,
        string $filename,
        int $statusCode = 200,
        array $headers = []
    ): self {
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filename)) ?: 'file';
        $defaultHeaders = [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($content),
            'Content-Disposition' => 'inline; filename="' . $safeFilename . '"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'private, no-store, max-age=0',
        ];

        return new self($statusCode, [], array_merge($defaultHeaders, $headers), $content);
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

    public function getRawBody(): ?string
    {
        return $this->rawBody;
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

        if ($this->rawBody !== null) {
            echo $this->rawBody;
            return;
        }

        echo $this->toJson();
    }
}
