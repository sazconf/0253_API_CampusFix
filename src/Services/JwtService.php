<?php

declare(strict_types=1);

namespace App\Services;

use App\Utils\Config;
use App\Utils\HttpException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Signs and verifies short-lived (15-minute) JWT access tokens using firebase/php-jwt.
 */
final class JwtService
{
    public const DEFAULT_ACCESS_TTL_SECONDS = 900;
    private const SUPPORTED_ALGORITHMS = ['HS256', 'HS384', 'HS512'];
    private const CANONICAL_ROLES = ['REPORTER', 'ADMIN', 'TECHNICIAN'];
    private const MIN_SECRET_LENGTH_BY_ALG = [
        'HS256' => 32,
        'HS384' => 48,
        'HS512' => 64,
    ];

    private string $secret;
    private string $algorithm;
    private string $issuer;
    private string $audience;
    private int $accessTtlSeconds;

    public function __construct(
        string $secret,
        string $algorithm = 'HS256',
        string $issuer = '',
        string $audience = '',
        int $accessTtlSeconds = self::DEFAULT_ACCESS_TTL_SECONDS
    ) {
        $normalizedAlg = strtoupper(trim($algorithm));
        if (!in_array($normalizedAlg, self::SUPPORTED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported JWT signing algorithm: {$algorithm}");
        }

        $minSecretLength = self::MIN_SECRET_LENGTH_BY_ALG[$normalizedAlg];
        if (strlen($secret) < $minSecretLength) {
            throw new RuntimeException(
                sprintf('JWT signing secret for %s must be at least %d characters long.', $normalizedAlg, $minSecretLength)
            );
        }

        if ($accessTtlSeconds <= 0) {
            throw new InvalidArgumentException('Access token TTL must be a positive integer.');
        }

        $this->secret = $secret;
        $this->algorithm = $normalizedAlg;
        $this->issuer = trim($issuer);
        $this->audience = trim($audience);
        $this->accessTtlSeconds = $accessTtlSeconds;
    }

    public static function fromConfig(): self
    {
        $authConfig = Config::get('auth', []);
        if (!is_array($authConfig)) {
            throw new RuntimeException('Authentication configuration is invalid.');
        }

        $secret = trim((string) ($authConfig['jwt_secret'] ?? ''));
        if ($secret === '') {
            $secret = trim((string) ($authConfig['token_secret'] ?? ''));
        }

        $algorithm = (string) ($authConfig['jwt_algorithm'] ?? 'HS256');
        $issuer = (string) ($authConfig['jwt_issuer'] ?? '');
        $audience = (string) ($authConfig['jwt_audience'] ?? '');
        $ttl = (int) ($authConfig['access_token_ttl_seconds'] ?? self::DEFAULT_ACCESS_TTL_SECONDS);

        return new self($secret, $algorithm, $issuer, $audience, $ttl);
    }

    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    public function getAccessTtlSeconds(): int
    {
        return $this->accessTtlSeconds;
    }

    /**
     * Issue a signed JWT access token for an authenticated user.
     *
     * @return array{token: string, expires_in: int, expires_at: string}
     */
    public function issueAccessToken(int $userId, string $role, ?int $now = null): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('JWT subject userId must be a positive integer.');
        }

        if (!in_array($role, self::CANONICAL_ROLES, true)) {
            throw new InvalidArgumentException("Invalid canonical role for JWT: {$role}");
        }

        $issuedAt = $now ?? time();
        $expiresAt = $issuedAt + $this->accessTtlSeconds;

        $payload = [
            'sub' => (string) $userId,
            'role' => $role,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'jti' => bin2hex(random_bytes(16)),
        ];

        if ($this->issuer !== '') {
            $payload['iss'] = $this->issuer;
        }

        if ($this->audience !== '') {
            $payload['aud'] = $this->audience;
        }

        $token = JWT::encode($payload, $this->secret, $this->algorithm);

        return [
            'token' => $token,
            'expires_in' => $this->accessTtlSeconds,
            'expires_at' => gmdate('c', $expiresAt),
        ];
    }

    /**
     * Verify signature, algorithm, expiry, issuer/audience, and claim structure.
     *
     * @return array{sub: int, role: string, iat: int, exp: int, iss: ?string, aud: ?string, jti: ?string}
     */
    public function verifyAccessToken(string $jwt): array
    {
        $trimmed = trim($jwt);
        if ($trimmed === '') {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        $segments = explode('.', $trimmed);
        if (count($segments) !== 3) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        try {
            $headerRaw = JWT::urlsafeB64Decode($segments[0]);
            $header = json_decode($headerRaw, true);
            if (!is_array($header) || !is_string($header['alg'] ?? null)) {
                throw HttpException::unauthorized('Invalid or expired access token.');
            }

            if ($header['alg'] !== $this->algorithm) {
                throw HttpException::unauthorized('Invalid or expired access token.');
            }

            $decoded = JWT::decode($trimmed, new Key($this->secret, $this->algorithm));
            $claims = (array) $decoded;
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        $subRaw = $claims['sub'] ?? null;
        if (!is_string($subRaw) && !is_int($subRaw)) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }
        $subParsed = filter_var((string) $subRaw, FILTER_VALIDATE_INT);
        if ($subParsed === false || $subParsed <= 0) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        $role = $claims['role'] ?? null;
        if (!is_string($role) || !in_array($role, self::CANONICAL_ROLES, true)) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (!is_int($iat) || !is_int($exp) || $exp <= $iat) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        if ($this->issuer !== '' && ($claims['iss'] ?? null) !== $this->issuer) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        if ($this->audience !== '' && ($claims['aud'] ?? null) !== $this->audience) {
            throw HttpException::unauthorized('Invalid or expired access token.');
        }

        return [
            'sub' => $subParsed,
            'role' => $role,
            'iat' => $iat,
            'exp' => $exp,
            'iss' => is_string($claims['iss'] ?? null) ? $claims['iss'] : null,
            'aud' => is_string($claims['aud'] ?? null) ? $claims['aud'] : null,
            'jti' => is_string($claims['jti'] ?? null) ? $claims['jti'] : null,
        ];
    }
}
