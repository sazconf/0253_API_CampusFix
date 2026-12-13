<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuthTokenModel;
use App\Models\UserModel;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\HttpException;
use App\Validators\Validator;
use PDO;
use PDOException;

/**
 * Business logic for Reporter registration, multi-role login, and session token lifecycle.
 */
final class AuthService
{
    public const DEFAULT_REFRESH_TTL_SECONDS = 604800;

    private PDO $pdo;
    private UserModel $users;
    private AuthTokenModel $tokens;
    private JwtService $jwtService;
    private int $refreshTtlSeconds;

    public function __construct(
        ?PDO $pdo = null,
        ?JwtService $jwtService = null,
        ?int $refreshTtlSeconds = null
    ) {
        $this->pdo = $pdo ?? Database::getConnection();
        $this->users = new UserModel($this->pdo);
        $this->tokens = new AuthTokenModel($this->pdo);
        $this->jwtService = $jwtService ?? JwtService::fromConfig();
        $this->refreshTtlSeconds = $refreshTtlSeconds
            ?? (int) Config::get('auth.refresh_token_ttl_seconds', self::DEFAULT_REFRESH_TTL_SECONDS);
    }

    /**
     * Publicly register a new REPORTER account.
     *
     * @param array<string, mixed> $payload
     * @return array{user: array<string, mixed>}
     */
    public function register(array $payload): array
    {
        if (array_key_exists('role', $payload) && $payload['role'] !== null) {
            $requestedRole = is_string($payload['role']) ? strtoupper(trim($payload['role'])) : $payload['role'];
            if ($requestedRole !== 'REPORTER') {
                throw HttpException::forbidden(
                    'Public registration is restricted to REPORTER accounts.'
                );
            }
        }

        $validated = Validator::validateOrFail($payload, [
            'name' => 'required|string|min:2|max:150',
            'email' => 'required|email|max:191',
            'password' => 'required|string|min:8|max:255|confirmed',
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $name = trim((string) $validated['name']);
        $password = (string) $validated['password'];

        if ($name === '') {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'name' => ['The name field is required.'],
            ]);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        try {
            $createdUser = Database::transaction(function () use ($name, $email, $passwordHash): array {
                if ($this->users->emailExists($email)) {
                    throw HttpException::conflict('Email address is already registered.');
                }

                return $this->users->createReporter($name, $email, $passwordHash);
            }, $this->pdo);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw HttpException::conflict('Email address is already registered.');
            }
            throw $exception;
        }

        return ['user' => $createdUser];
    }

    /**
     * Authenticate an active, non-deleted user and issue JWT + opaque refresh token pair.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function login(array $payload): array
    {
        $validated = Validator::validateOrFail($payload, [
            'email' => 'required|email|max:191',
            'password' => 'required|string',
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $password = (string) $validated['password'];

        $user = $this->users->findByEmail($email);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            throw HttpException::unauthorized('Invalid email or password.');
        }

        if ($user['deleted_at'] !== null || !(bool) ((int) $user['is_active'])) {
            throw HttpException::forbidden('Account is inactive or unavailable.');
        }

        return $this->issueSessionTokens($user);
    }

    /**
     * Atomically rotate a valid refresh token and issue a fresh JWT + refresh token pair.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function refresh(array $payload): array
    {
        $validated = Validator::validateOrFail($payload, [
            'refresh_token' => 'required|string',
        ]);

        $tokenHash = hash('sha256', (string) $validated['refresh_token']);
        $nowUtc = gmdate('Y-m-d H:i:s');

        return Database::transaction(function () use ($tokenHash, $nowUtc): array {
            $record = $this->tokens->findByTokenHash($tokenHash, true);
            if ($record === null || $record['revoked_at'] !== null || (string) $record['expires_at'] <= $nowUtc) {
                throw HttpException::unauthorized('Invalid or expired refresh token.');
            }

            $user = $this->users->findById((int) $record['user_id']);
            if ($user === null || $user['deleted_at'] !== null || !(bool) ((int) $user['is_active'])) {
                throw HttpException::unauthorized('Account is inactive or unavailable.');
            }

            if (!$this->tokens->revokeByIdAtomic((int) $record['id'], $nowUtc)) {
                throw HttpException::unauthorized('Invalid or expired refresh token.');
            }

            return $this->issueSessionTokens($user);
        }, $this->pdo);
    }

    /**
     * Revoke only the current session's refresh token (leaving other sessions intact).
     *
     * @param array<string, mixed> $payload
     */
    public function logout(array $payload, ?int $authenticatedUserId = null): void
    {
        $validated = Validator::validateOrFail($payload, [
            'refresh_token' => 'required|string',
        ]);

        $tokenHash = hash('sha256', (string) $validated['refresh_token']);
        $nowUtc = gmdate('Y-m-d H:i:s');

        Database::transaction(function () use ($tokenHash, $nowUtc, $authenticatedUserId): void {
            $record = $this->tokens->findByTokenHash($tokenHash, true);
            if ($record === null || $record['revoked_at'] !== null) {
                throw HttpException::unauthorized('Invalid or already revoked refresh token.');
            }

            if ($authenticatedUserId !== null && (int) $record['user_id'] !== $authenticatedUserId) {
                throw HttpException::forbidden('Refresh token does not belong to the authenticated user.');
            }

            if (!$this->tokens->revokeByIdAtomic((int) $record['id'], $nowUtc)) {
                throw HttpException::unauthorized('Invalid or already revoked refresh token.');
            }
        }, $this->pdo);
    }

    /**
     * Issue a new 15-minute JWT and persist a newly generated 7-day hashed refresh token.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function issueSessionTokens(array $user): array
    {
        $userId = (int) $user['id'];
        $role = (string) $user['role'];

        $accessToken = $this->jwtService->issueAccessToken($userId, $role);
        $rawRefreshToken = bin2hex(random_bytes(32));
        $refreshHash = hash('sha256', $rawRefreshToken);
        $refreshExpiresAtUtc = gmdate('Y-m-d H:i:s', time() + $this->refreshTtlSeconds);

        $this->tokens->create($userId, $refreshHash, $refreshExpiresAtUtc);

        return [
            'access_token' => $accessToken['token'],
            'token_type' => 'Bearer',
            'expires_in' => $accessToken['expires_in'],
            'refresh_token' => $rawRefreshToken,
            'refresh_expires_in' => $this->refreshTtlSeconds,
            'user' => UserModel::sanitize($user),
        ];
    }
}
