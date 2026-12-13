<?php

declare(strict_types=1);

use App\Application;
use App\Database\AdminSeeder;
use App\Database\MigrationRunner;
use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use App\Models\UserModel;
use App\Routing\Router;
use App\Services\AuthService;
use App\Services\JwtService;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;
use Firebase\JWT\JWT;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function m5Assert(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function m5AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m5Assert(true, $label);
    } else {
        m5Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

Env::load($basePath, true);
Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

// =========================================================================
// PART A: ISOLATED JWT SERVICE UNIT TESTS
// =========================================================================
$jwtSecret = 'test_jwt_signing_secret_with_at_least_64_characters_for_hs256_hs512';
$jwtService = new JwtService($jwtSecret, 'HS256', 'http://campusfix-api.local', 'campusfix-client', 900);

$issued = $jwtService->issueAccessToken(10, 'REPORTER');
m5AssertSame(900, $issued['expires_in'], 'JWT access token TTL defaults to 900 seconds (15 minutes)');
$claims = $jwtService->verifyAccessToken($issued['token']);
m5AssertSame(10, $claims['sub'], 'JWT sub claim matches user ID');
m5AssertSame('REPORTER', $claims['role'], 'JWT role claim matches canonical role');
m5AssertSame(900, $claims['exp'] - $claims['iat'], 'JWT exp - iat equals 900 seconds');

// Tampered signature
$parts = explode('.', $issued['token']);
$tampered = $parts[0] . '.' . $parts[1] . '.' . strrev($parts[2]);
$tamperedRejected = false;
try {
    $jwtService->verifyAccessToken($tampered);
} catch (HttpException $e) {
    $tamperedRejected = $e->getStatusCode() === 401;
}
m5Assert($tamperedRejected, 'JWT rejects invalid signature with 401');

// Expired token
$expiredIssued = $jwtService->issueAccessToken(10, 'REPORTER', time() - 1200);
$expiredRejected = false;
try {
    $jwtService->verifyAccessToken($expiredIssued['token']);
} catch (HttpException $e) {
    $expiredRejected = $e->getStatusCode() === 401;
}
m5Assert($expiredRejected, 'JWT rejects expired token with 401');

// Malformed token
$malformedRejected = false;
try {
    $jwtService->verifyAccessToken('not-even-three-segments');
} catch (HttpException $e) {
    $malformedRejected = $e->getStatusCode() === 401;
}
m5Assert($malformedRejected, 'JWT rejects malformed token with 401');

// Unsupported / mismatched algorithm (HS512 token & alg=none)
$hs512Token = JWT::encode([
    'sub' => '10',
    'role' => 'REPORTER',
    'iat' => time(),
    'exp' => time() + 900,
    'iss' => 'http://campusfix-api.local',
    'aud' => 'campusfix-client',
], $jwtSecret, 'HS512');
$algMismatchRejected = false;
try {
    $jwtService->verifyAccessToken($hs512Token);
} catch (HttpException $e) {
    $algMismatchRejected = $e->getStatusCode() === 401;
}
m5Assert($algMismatchRejected, 'JWT rejects token signed with unconfigured algorithm (HS512 vs HS256)');

$noneAlgHeader = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
$noneAlgToken = $noneAlgHeader . '.' . $parts[1] . '.';
$noneAlgRejected = false;
try {
    $jwtService->verifyAccessToken($noneAlgToken);
} catch (HttpException $e) {
    $noneAlgRejected = $e->getStatusCode() === 401;
}
m5Assert($noneAlgRejected, 'JWT rejects alg=none token with 401');

$unsupportedAlgConstructor = false;
try {
    new JwtService($jwtSecret, 'RS256');
} catch (InvalidArgumentException) {
    $unsupportedAlgConstructor = true;
}
m5Assert($unsupportedAlgConstructor, 'JwtService rejects unsupported symmetric config algorithm');

// Invalid claims (wrong issuer, wrong audience, invalid role, non-numeric sub)
$badClaimPayloads = [
    'wrong issuer' => ['sub' => '10', 'role' => 'REPORTER', 'iat' => time(), 'exp' => time() + 900, 'iss' => 'http://evil.local', 'aud' => 'campusfix-client'],
    'wrong audience' => ['sub' => '10', 'role' => 'REPORTER', 'iat' => time(), 'exp' => time() + 900, 'iss' => 'http://campusfix-api.local', 'aud' => 'other-client'],
    'invalid role claim' => ['sub' => '10', 'role' => 'SUPERUSER', 'iat' => time(), 'exp' => time() + 900, 'iss' => 'http://campusfix-api.local', 'aud' => 'campusfix-client'],
    'invalid sub claim' => ['sub' => 'abc', 'role' => 'REPORTER', 'iat' => time(), 'exp' => time() + 900, 'iss' => 'http://campusfix-api.local', 'aud' => 'campusfix-client'],
];
foreach ($badClaimPayloads as $label => $claimPayload) {
    $badJwt = JWT::encode($claimPayload, $jwtSecret, 'HS256');
    $rejected = false;
    try {
        $jwtService->verifyAccessToken($badJwt);
    } catch (HttpException $e) {
        $rejected = $e->getStatusCode() === 401;
    }
    m5Assert($rejected, "JWT rejects {$label} with 401");
}

// =========================================================================
// PART B: LIVE DATABASE AUTHENTICATION & AUTHORIZATION INTEGRATION TESTS
// =========================================================================
$dbConfig = Config::get('database', []);
$serverDsn = sprintf(
    'mysql:host=%s;port=%d;charset=%s',
    (string) $dbConfig['host'],
    (int) $dbConfig['port'],
    (string) $dbConfig['charset']
);
$serverPdo = new PDO($serverDsn, (string) $dbConfig['username'], (string) ($dbConfig['password'] ?? ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$testDbName = 'campusfix_test_m5';

try {
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    $serverPdo->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $testDbConfig = $dbConfig;
    $testDbConfig['database'] = $testDbName;
    $testPdo = Database::createConnection($testDbConfig);

    $runner = new MigrationRunner($testPdo, $basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $runner->migrate();

    // Point shared Database singleton to temporary isolated database
    Database::setConnection($testPdo);
    $app = new Application($basePath, true);

    // ---------------------------------------------------------------------
    // 1. REGISTRATION
    // ---------------------------------------------------------------------
    $regReq = Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Rina Reporter',
        'email' => 'Rina@UMY.ac.id',
        'password' => 'ReporterPass#2026',
        'password_confirmation' => 'ReporterPass#2026',
    ]);
    $regRes = $app->handle($regReq);
    $regPayload = $regRes->getPayload();
    m5AssertSame(201, $regRes->getStatusCode(), 'Register returns 201 Created');
    m5AssertSame(true, $regPayload['success'] ?? null, 'Register response follows success=true envelope');
    m5AssertSame('REPORTER', $regPayload['data']['user']['role'] ?? null, 'Register assigns REPORTER role on server');
    m5Assert(!isset($regPayload['data']['user']['password_hash']), 'Register response does not expose password_hash');

    $dbReporter = $testPdo->query("SELECT * FROM users WHERE email = 'rina@umy.ac.id'")->fetch();
    m5Assert($dbReporter !== false && ($dbReporter['password_hash'] ?? '') !== 'ReporterPass#2026', 'Registered password is not stored in plaintext');
    m5Assert(password_verify('ReporterPass#2026', (string) ($dbReporter['password_hash'] ?? '')), 'Registered password hash verifies via password_verify()');

    // Duplicate email rejected (409)
    $dupRes = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Duplicate Reporter',
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
        'password_confirmation' => 'ReporterPass#2026',
    ]));
    m5AssertSame(409, $dupRes->getStatusCode(), 'Duplicate email registration returns 409 Conflict');

    // Password confirmation validation (422)
    $mismatchRes = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Bad Confirm',
        'email' => 'badconfirm@umy.ac.id',
        'password' => 'ReporterPass#2026',
        'password_confirmation' => 'WrongConfirm#2026',
    ]));
    m5AssertSame(422, $mismatchRes->getStatusCode(), 'Mismatched password_confirmation returns 422');
    m5Assert(isset($mismatchRes->getPayload()['errors']['password']), '422 includes password confirmation error');

    // Attempting to register as ADMIN or TECHNICIAN rejected (403)
    $adminRegRes = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Fake Admin',
        'email' => 'fakeadmin@umy.ac.id',
        'password' => 'AdminPass#2026',
        'password_confirmation' => 'AdminPass#2026',
        'role' => 'ADMIN',
    ]));
    m5AssertSame(403, $adminRegRes->getStatusCode(), 'Attempting public registration as ADMIN returns 403');

    $techRegRes = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Fake Tech',
        'email' => 'faketech@umy.ac.id',
        'password' => 'TechPass#2026',
        'password_confirmation' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ]));
    m5AssertSame(403, $techRegRes->getStatusCode(), 'Attempting public registration as TECHNICIAN returns 403');

    // Provision ADMIN via AdminSeeder and seed TECHNICIAN + inactive + deleted test accounts
    $adminSeeder = new AdminSeeder($testPdo);
    $adminSeeded = $adminSeeder->seed('Campus Admin', 'admin@campusfix.local', 'AdminPass#2026');
    $adminId = (int) $adminSeeded['id'];

    $techPasswordHash = password_hash('TechPass#2026', PASSWORD_DEFAULT);
    $testPdo->prepare(
        "INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
         VALUES ('Tono Tech', 'tech@campusfix.local', :hash, 'TECHNICIAN', 1, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute(['hash' => $techPasswordHash]);
    $techId = (int) $testPdo->lastInsertId();

    $inactiveHash = password_hash('InactivePass#2026', PASSWORD_DEFAULT);
    $testPdo->prepare(
        "INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
         VALUES ('Inactive User', 'inactive@campusfix.local', :hash, 'REPORTER', 0, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute(['hash' => $inactiveHash]);

    $deletedHash = password_hash('DeletedPass#2026', PASSWORD_DEFAULT);
    $testPdo->prepare(
        "INSERT INTO users (name, email, password_hash, role, is_active, deleted_at, created_at, updated_at)
         VALUES ('Deleted User', 'deleted@campusfix.local', :hash, 'REPORTER', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute(['hash' => $deletedHash]);

    // ---------------------------------------------------------------------
    // 2. LOGIN FOR ALL THREE ROLES + FAILURE CASES
    // ---------------------------------------------------------------------
    $reporterLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
    ]));
    $reporterLoginData = $reporterLoginRes->getPayload()['data'] ?? [];
    m5AssertSame(200, $reporterLoginRes->getStatusCode(), 'REPORTER login returns 200');
    m5AssertSame('REPORTER', $reporterLoginData['user']['role'] ?? null, 'REPORTER login returns REPORTER role');
    m5AssertSame(900, $reporterLoginData['expires_in'] ?? null, 'Access token expires_in is 900s');
    m5AssertSame(604800, $reporterLoginData['refresh_expires_in'] ?? null, 'Refresh token refresh_expires_in is 604800s (7 days)');
    m5Assert(!isset($reporterLoginData['user']['password_hash']), 'Login user payload hides password_hash');

    $appJwtSvc = JwtService::fromConfig();
    $loginJwtClaims = $appJwtSvc->verifyAccessToken((string) $reporterLoginData['access_token']);
    m5AssertSame(900, $loginJwtClaims['exp'] - $loginJwtClaims['iat'], 'Issued login JWT has 15-minute expiry');

    $rawReporterRefresh = (string) $reporterLoginData['refresh_token'];
    $expectedHash = hash('sha256', $rawReporterRefresh);
    $storedTokenRow = $testPdo->prepare('SELECT * FROM auth_tokens WHERE token_hash = :hash');
    $storedTokenRow->execute(['hash' => $expectedHash]);
    $tokenRecord = $storedTokenRow->fetch();
    m5Assert($tokenRecord !== false, 'Refresh token is stored as SHA-256 hash in auth_tokens');
    $rawStoredCheck = $testPdo->prepare('SELECT COUNT(*) FROM auth_tokens WHERE token_hash = :raw');
    $rawStoredCheck->execute(['raw' => $rawReporterRefresh]);
    m5AssertSame(0, (int) $rawStoredCheck->fetchColumn(), 'Raw refresh token is never stored in database');
    $refreshDelta = strtotime((string) $tokenRecord['expires_at'] . ' UTC') - time();
    m5Assert($refreshDelta > 604000 && $refreshDelta <= 604805, 'Stored refresh token expires ~7 days in future');

    $adminLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]));
    m5AssertSame(200, $adminLoginRes->getStatusCode(), 'ADMIN login returns 200');
    m5AssertSame('ADMIN', $adminLoginRes->getPayload()['data']['user']['role'] ?? null, 'ADMIN login returns ADMIN role');

    $techLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech@campusfix.local',
        'password' => 'TechPass#2026',
    ]));
    m5AssertSame(200, $techLoginRes->getStatusCode(), 'TECHNICIAN login returns 200');
    m5AssertSame('TECHNICIAN', $techLoginRes->getPayload()['data']['user']['role'] ?? null, 'TECHNICIAN login returns TECHNICIAN role');

    $wrongPassRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rina@umy.ac.id',
        'password' => 'WrongPassword123',
    ]));
    $unknownEmailRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'nobody@umy.ac.id',
        'password' => 'WrongPassword123',
    ]));
    m5AssertSame(401, $wrongPassRes->getStatusCode(), 'Wrong password returns 401');
    m5AssertSame(401, $unknownEmailRes->getStatusCode(), 'Unknown email returns 401');
    m5AssertSame(
        $wrongPassRes->getPayload()['message'] ?? null,
        $unknownEmailRes->getPayload()['message'] ?? null,
        'Login error message does not disclose whether email exists'
    );

    $inactiveLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'inactive@campusfix.local',
        'password' => 'InactivePass#2026',
    ]));
    m5AssertSame(403, $inactiveLoginRes->getStatusCode(), 'Inactive account login rejected (403)');

    $deletedLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'deleted@campusfix.local',
        'password' => 'DeletedPass#2026',
    ]));
    m5AssertSame(403, $deletedLoginRes->getStatusCode(), 'Soft-deleted account login rejected (403)');

    // ---------------------------------------------------------------------
    // 3. REFRESH TOKEN ROTATION & MULTIPLE SESSIONS
    // ---------------------------------------------------------------------
    // Open a second concurrent session for Reporter
    $reporterSession2Res = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
    ]));
    $session2Refresh = (string) ($reporterSession2Res->getPayload()['data']['refresh_token'] ?? '');
    m5Assert($session2Refresh !== '' && $session2Refresh !== $rawReporterRefresh, 'Concurrent sessions receive distinct refresh tokens');

    // Rotate Session 1 refresh token
    $refreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $rawReporterRefresh,
    ]));
    $rotatedData = $refreshRes->getPayload()['data'] ?? [];
    m5AssertSame(200, $refreshRes->getStatusCode(), 'Refresh rotation returns 200');
    $rotatedRefreshToken = (string) ($rotatedData['refresh_token'] ?? '');
    m5Assert($rotatedRefreshToken !== '' && $rotatedRefreshToken !== $rawReporterRefresh, 'Refresh issues a brand-new refresh token');

    // Old token must be rejected
    $reuseRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $rawReporterRefresh,
    ]));
    m5AssertSame(401, $reuseRes->getStatusCode(), 'Previously rotated refresh token is rejected with 401');

    // Concurrent refresh simulation using two separate PDO connections on the same token
    $raceLoginRes = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech@campusfix.local',
        'password' => 'TechPass#2026',
    ]));
    $raceToken = (string) $raceLoginRes->getPayload()['data']['refresh_token'];
    $connA = Database::createConnection($testDbConfig);
    $connB = Database::createConnection($testDbConfig);
    $authServiceA = new AuthService($connA, $appJwtSvc);
    $authServiceB = new AuthService($connB, $appJwtSvc);

    $firstRaceResult = $authServiceA->refresh(['refresh_token' => $raceToken]);
    m5Assert(($firstRaceResult['refresh_token'] ?? '') !== $raceToken, 'First concurrent refresh call succeeds and rotates token');
    $secondRaceRejected = false;
    try {
        $authServiceB->refresh(['refresh_token' => $raceToken]);
    } catch (HttpException $e) {
        $secondRaceRejected = $e->getStatusCode() === 401;
    }
    m5Assert($secondRaceRejected, 'Second connection cannot reuse rotated refresh token');

    // Also test FOR UPDATE blocking + post-commit atomic rejection
    $raceToken2 = (string) $firstRaceResult['refresh_token'];
    $raceHash2 = hash('sha256', $raceToken2);
    $connA->beginTransaction();
    $lockStmt = $connA->prepare('SELECT id FROM auth_tokens WHERE token_hash = :hash FOR UPDATE');
    $lockStmt->execute(['hash' => $raceHash2]);
    $lockedRowId = (int) $lockStmt->fetchColumn();
    $connA->prepare('UPDATE auth_tokens SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL')
        ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $lockedRowId]);
    $connA->commit();
    $afterLockRejected = false;
    try {
        $authServiceB->refresh(['refresh_token' => $raceToken2]);
    } catch (HttpException $e) {
        $afterLockRejected = $e->getStatusCode() === 401;
    }
    m5Assert($afterLockRejected, 'Locked & revoked token is rejected atomically on competing connection');

    // Unknown refresh token rejected
    $unknownRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => bin2hex(random_bytes(32)),
    ]));
    m5AssertSame(401, $unknownRefreshRes->getStatusCode(), 'Unknown refresh token returns 401');

    // Expired refresh token rejected
    $expiredRaw = bin2hex(random_bytes(32));
    $testPdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at, revoked_at, created_at)
         VALUES (:uid, :hash, :exp, NULL, :created)'
    )->execute([
        'uid' => $techId,
        'hash' => hash('sha256', $expiredRaw),
        'exp' => gmdate('Y-m-d H:i:s', time() - 60),
        'created' => gmdate('Y-m-d H:i:s', time() - 3600),
    ]);
    $expiredRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $expiredRaw,
    ]));
    m5AssertSame(401, $expiredRefreshRes->getStatusCode(), 'Expired refresh token returns 401');

    // Manually revoked refresh token rejected
    $revokedRaw = bin2hex(random_bytes(32));
    $testPdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at, revoked_at, created_at)
         VALUES (:uid, :hash, :exp, :rev, :created)'
    )->execute([
        'uid' => $techId,
        'hash' => hash('sha256', $revokedRaw),
        'exp' => gmdate('Y-m-d H:i:s', time() + 3600),
        'rev' => gmdate('Y-m-d H:i:s', time() - 10),
        'created' => gmdate('Y-m-d H:i:s', time() - 3600),
    ]);
    $revokedRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $revokedRaw,
    ]));
    m5AssertSame(401, $revokedRefreshRes->getStatusCode(), 'Revoked refresh token returns 401');

    // Refresh rejected when user becomes inactive or soft-deleted
    $testPdo->prepare("UPDATE users SET is_active = 0 WHERE id = :id")->execute(['id' => $techId]);
    $inactiveRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => (string) $techLoginRes->getPayload()['data']['refresh_token'],
    ]));
    m5AssertSame(401, $inactiveRefreshRes->getStatusCode(), 'Refresh fails with 401 when user is inactive');

    $testPdo->prepare("UPDATE users SET is_active = 1, deleted_at = UTC_TIMESTAMP() WHERE id = :id")->execute(['id' => $techId]);
    $deletedRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => (string) $techLoginRes->getPayload()['data']['refresh_token'],
    ]));
    m5AssertSame(401, $deletedRefreshRes->getStatusCode(), 'Refresh fails with 401 when user is soft-deleted');
    // Restore tech user for role middleware tests
    $testPdo->prepare("UPDATE users SET is_active = 1, deleted_at = NULL WHERE id = :id")->execute(['id' => $techId]);

    // ---------------------------------------------------------------------
    // 4. LOGOUT (SINGLE SESSION ONLY)
    // ---------------------------------------------------------------------
    $logoutRes = $app->handle(Request::create(
        'POST',
        '/api/v1/auth/logout',
        [],
        ['refresh_token' => $rotatedRefreshToken],
        ['Authorization' => 'Bearer ' . (string) $rotatedData['access_token']]
    ));
    $logoutPayload = $logoutRes->getPayload();
    m5AssertSame(200, $logoutRes->getStatusCode(), 'Logout returns 200');
    m5AssertSame(true, $logoutPayload['success'] ?? null, 'Logout returns standardized success envelope');
    m5Assert(isset($logoutPayload['meta']['timestamp']), 'Logout envelope includes meta.timestamp');

    // Logged-out refresh token rejected
    $postLogoutRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $rotatedRefreshToken,
    ]));
    m5AssertSame(401, $postLogoutRefreshRes->getStatusCode(), 'Refresh token revoked on logout is rejected with 401');

    // Other active session (Session 2) remains active and refreshes cleanly
    $session2AfterLogoutRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], [
        'refresh_token' => $session2Refresh,
    ]));
    m5AssertSame(200, $session2AfterLogoutRes->getStatusCode(), 'Other concurrent session stays active after single-session logout');

    // ---------------------------------------------------------------------
    // 5. AUTHENTICATION & ROLE AUTHORIZATION MIDDLEWARE
    // ---------------------------------------------------------------------
    $protectedRouter = new Router();
    $authMiddleware = new AuthMiddleware($appJwtSvc, new UserModel($testPdo));

    $protectedRouter->get(
        '/test/reporter-only',
        static fn (Request $req): Response => Response::success([
            'user_id' => $req->attribute('auth_user_id'),
            'role' => $req->attribute('auth_role'),
        ]),
        [$authMiddleware, new RoleMiddleware(['REPORTER'])]
    );
    $protectedRouter->get(
        '/test/staff-only',
        static fn (Request $req): Response => Response::success([
            'role' => $req->attribute('auth_role'),
        ]),
        [$authMiddleware, new RoleMiddleware(['ADMIN', 'TECHNICIAN'])]
    );

    $reporterJwt = (string) $session2AfterLogoutRes->getPayload()['data']['access_token'];
    $adminJwt = (string) $adminLoginRes->getPayload()['data']['access_token'];
    $techJwt = (string) $techLoginRes->getPayload()['data']['access_token'];

    // Missing Bearer token -> 401
    $missingBearerCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/reporter-only'));
    } catch (HttpException $e) {
        $missingBearerCode = $e->getStatusCode();
    }
    m5AssertSame(401, $missingBearerCode, 'Missing Bearer token returns 401');

    // Invalid Bearer token -> 401
    $invalidBearerCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/reporter-only', [], [], [
            'Authorization' => 'Bearer invalid.jwt.token',
        ]));
    } catch (HttpException $e) {
        $invalidBearerCode = $e->getStatusCode();
    }
    m5AssertSame(401, $invalidBearerCode, 'Invalid Bearer token returns 401');

    // Matching role allowed (200)
    $repOk = $protectedRouter->dispatch(Request::create('GET', '/test/reporter-only', [], [], [
        'Authorization' => 'Bearer ' . $reporterJwt,
    ]));
    m5AssertSame(200, $repOk->getStatusCode(), 'Reporter accesses REPORTER-only route (200)');
    m5AssertSame('REPORTER', $repOk->getPayload()['data']['role'] ?? null, 'AuthMiddleware attaches canonical DB role');

    // Incorrect role returns 403
    $wrongRoleCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/reporter-only', [], [], [
            'Authorization' => 'Bearer ' . $adminJwt,
        ]));
    } catch (HttpException $e) {
        $wrongRoleCode = $e->getStatusCode();
    }
    m5AssertSame(403, $wrongRoleCode, 'Authenticated ADMIN on REPORTER-only route receives 403 Forbidden');

    // Multiple permitted roles allow ADMIN & TECHNICIAN and reject REPORTER
    $staffAdminRes = $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
        'Authorization' => 'Bearer ' . $adminJwt,
    ]));
    m5AssertSame(200, $staffAdminRes->getStatusCode(), 'Multi-role middleware allows ADMIN');

    $staffTechRes = $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
        'Authorization' => 'Bearer ' . $techJwt,
    ]));
    m5AssertSame(200, $staffTechRes->getStatusCode(), 'Multi-role middleware allows TECHNICIAN');

    $staffReporterCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
            'Authorization' => 'Bearer ' . $reporterJwt,
        ]));
    } catch (HttpException $e) {
        $staffReporterCode = $e->getStatusCode();
    }
    m5AssertSame(403, $staffReporterCode, 'Multi-role middleware rejects REPORTER with 403');

    // Canonical DB role override check: JWT has REPORTER, DB role changed to TECHNICIAN -> DB role wins
    $reporterId = (int) ($dbReporter['id']);
    $testPdo->prepare("UPDATE users SET role = 'TECHNICIAN' WHERE id = :id")->execute(['id' => $reporterId]);
    $promotedRes = $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
        'Authorization' => 'Bearer ' . $reporterJwt,
    ]));
    m5AssertSame('TECHNICIAN', $promotedRes->getPayload()['data']['role'] ?? null, 'AuthMiddleware trusts canonical DB role over stale JWT role claim');

    // Inactive user with valid JWT returns 401 on protected endpoint
    $testPdo->prepare("UPDATE users SET is_active = 0 WHERE id = :id")->execute(['id' => $reporterId]);
    $inactiveJwtCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
            'Authorization' => 'Bearer ' . $reporterJwt,
        ]));
    } catch (HttpException $e) {
        $inactiveJwtCode = $e->getStatusCode();
    }
    m5AssertSame(401, $inactiveJwtCode, 'Inactive user with non-expired JWT returns 401 on protected endpoint');

    // Soft-deleted user with valid JWT returns 401 on protected endpoint
    $testPdo->prepare("UPDATE users SET is_active = 1, deleted_at = UTC_TIMESTAMP() WHERE id = :id")->execute(['id' => $reporterId]);
    $deletedJwtCode = null;
    try {
        $protectedRouter->dispatch(Request::create('GET', '/test/staff-only', [], [], [
            'Authorization' => 'Bearer ' . $reporterJwt,
        ]));
    } catch (HttpException $e) {
        $deletedJwtCode = $e->getStatusCode();
    }
    m5AssertSame(401, $deletedJwtCode, 'Soft-deleted user with non-expired JWT returns 401 on protected endpoint');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
}

echo sprintf("\nMilestone 5 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
