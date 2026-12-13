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
