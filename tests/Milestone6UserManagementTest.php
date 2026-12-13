<?php

declare(strict_types=1);

use App\Application;
use App\Database\AdminSeeder;
use App\Database\MigrationRunner;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Request;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function m6Assert(bool $condition, string $label): void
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

function m6AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m6Assert(true, $label);
    } else {
        m6Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

Env::load($basePath, true);
Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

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

$testDbName = 'campusfix_test_m6';

try {
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    $serverPdo->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $testDbConfig = $dbConfig;
    $testDbConfig['database'] = $testDbName;
    $testPdo = Database::createConnection($testDbConfig);

    $runner = new MigrationRunner($testPdo, $basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $runner->migrate();

    Database::setConnection($testPdo);
    $app = new Application($basePath, true);

    // Seed out-of-band Admin and login tokens for ADMIN, REPORTER, and TECHNICIAN callers
    $adminSeeder = new AdminSeeder($testPdo);
    $adminSeed = $adminSeeder->seed('System Admin', 'admin@campusfix.local', 'AdminPass#2026');
    $adminId = (int) $adminSeed['id'];

    $adminLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]));
    $adminJwt = (string) ($adminLogin->getPayload()['data']['access_token'] ?? '');
    $adminAuthHeader = ['Authorization' => 'Bearer ' . $adminJwt];

    // Publicly register a Reporter caller
    $repReg = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Rina Reporter',
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
        'password_confirmation' => 'ReporterPass#2026',
    ]));
    $reporterCallerId = (int) ($repReg->getPayload()['data']['user']['id'] ?? 0);
    $repLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
    ]));
    $reporterAuthHeader = ['Authorization' => 'Bearer ' . (string) ($repLogin->getPayload()['data']['access_token'] ?? '')];

    // Admin creates a Technician caller
    $techCreateRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tono Technician',
        'email' => 'tono.tech@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminAuthHeader));
    m6AssertSame(201, $techCreateRes->getStatusCode(), 'Admin creates TECHNICIAN account (201)');
    $techCallerId = (int) ($techCreateRes->getPayload()['data']['user']['id'] ?? 0);

    $techLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tono.tech@umy.ac.id',
        'password' => 'TechPass#2026',
    ]));
    $techAuthHeader = ['Authorization' => 'Bearer ' . (string) ($techLogin->getPayload()['data']['access_token'] ?? '')];

    // ---------------------------------------------------------------------
    // 1. AUTHORIZATION ACROSS ALL SIX ENDPOINTS
    // ---------------------------------------------------------------------
    $endpoints = [
        ['GET', '/api/v1/users', []],
        ['POST', '/api/v1/users', ['name' => 'X', 'email' => 'x@umy.ac.id', 'password' => 'Password123', 'role' => 'REPORTER']],
        ['GET', '/api/v1/users/' . $reporterCallerId, []],
        ['PATCH', '/api/v1/users/' . $reporterCallerId, ['name' => 'Rina Updated']],
        ['PATCH', '/api/v1/users/' . $reporterCallerId . '/status', ['is_active' => true]],
        ['DELETE', '/api/v1/users/' . $reporterCallerId, []],
    ];

    foreach ($endpoints as [$method, $uri, $body]) {
        $unauth = $app->handle(Request::create($method, $uri, [], $body));
        m6AssertSame(401, $unauth->getStatusCode(), "Unauthenticated {$method} {$uri} returns 401");

        $repForbidden = $app->handle(Request::create($method, $uri, [], $body, $reporterAuthHeader));
        m6AssertSame(403, $repForbidden->getStatusCode(), "REPORTER {$method} {$uri} returns 403");

        $techForbidden = $app->handle(Request::create($method, $uri, [], $body, $techAuthHeader));
        m6AssertSame(403, $techForbidden->getStatusCode(), "TECHNICIAN {$method} {$uri} returns 403");
    }

    // ---------------------------------------------------------------------
    // 2. USER CREATION (POST /api/v1/users)
    // ---------------------------------------------------------------------
    $createdRepRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Budi Reporter',
        'email' => 'Budi.Student@UMY.ac.id',
        'password' => 'BudiPass#2026',
        'role' => 'REPORTER',
    ], $adminAuthHeader));
    $createdRepUser = $createdRepRes->getPayload()['data']['user'] ?? [];
    m6AssertSame(201, $createdRepRes->getStatusCode(), 'Admin creates REPORTER account (201)');
    m6AssertSame('REPORTER', $createdRepUser['role'] ?? null, 'Created user has role REPORTER');
    m6AssertSame('budi.student@umy.ac.id', $createdRepUser['email'] ?? null, 'Created email is normalized lowercase');
    m6Assert(!isset($createdRepUser['password_hash']), 'Create user response hides password_hash');
    $budiId = (int) ($createdRepUser['id'] ?? 0);

    $budiDb = $testPdo->query("SELECT password_hash FROM users WHERE id = {$budiId}")->fetch();
    m6Assert(($budiDb['password_hash'] ?? '') !== 'BudiPass#2026', 'Created user password is not plaintext');
    m6Assert(password_verify('BudiPass#2026', (string) ($budiDb['password_hash'] ?? '')), 'Created user password verifies with password_verify()');

    // Create a second Technician for listing/pagination coverage
    $tech2Res = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Sari Technician',
        'email' => 'sari.tech@umy.ac.id',
        'password' => 'SariPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminAuthHeader));
    $sariId = (int) ($tech2Res->getPayload()['data']['user']['id'] ?? 0);

    // Reject ADMIN creation (403)
    $createAdminRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Evil Admin',
        'email' => 'evil.admin@umy.ac.id',
        'password' => 'EvilPass#2026',
        'role' => 'ADMIN',
    ], $adminAuthHeader));
    m6AssertSame(403, $createAdminRes->getStatusCode(), 'Admin creating another ADMIN returns 403');

    // Reject invalid role (422)
    $invalidRoleRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Super User',
        'email' => 'super@umy.ac.id',
        'password' => 'SuperPass#2026',
        'role' => 'MANAGER',
    ], $adminAuthHeader));
    m6AssertSame(422, $invalidRoleRes->getStatusCode(), 'Invalid role returns 422');

    // Reject duplicate email (409)
    $dupEmailRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Dup Budi',
        'email' => 'budi.student@umy.ac.id',
        'password' => 'DupPass#2026',
        'role' => 'REPORTER',
    ], $adminAuthHeader));
    m6AssertSame(409, $dupEmailRes->getStatusCode(), 'Duplicate email returns 409');

    // Validate required fields (422)
    $missingFieldsRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => '',
        'email' => 'invalid-email',
    ], $adminAuthHeader));
    m6AssertSame(422, $missingFieldsRes->getStatusCode(), 'Missing/invalid create fields return 422');

    // Reject mass assignment of internal fields (422)
    $massAssignRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Mass Assign',
        'email' => 'mass@umy.ac.id',
        'password' => 'MassPass#2026',
        'role' => 'REPORTER',
        'is_active' => false,
        'deleted_at' => '2026-01-01 00:00:00',
    ], $adminAuthHeader));
    m6AssertSame(422, $massAssignRes->getStatusCode(), 'Mass assignment on create returns 422');

    // ---------------------------------------------------------------------
    // 3. LISTING, SEARCH, FILTERING & PAGINATION (GET /api/v1/users)
    // ---------------------------------------------------------------------
    $listAllRes = $app->handle(Request::create('GET', '/api/v1/users', [], [], $adminAuthHeader));
    $listPayload = $listAllRes->getPayload();
    m6AssertSame(200, $listAllRes->getStatusCode(), 'Admin lists users (200)');
    m6AssertSame(4, count($listPayload['data'] ?? []), 'List returns all 4 REPORTER/TECHNICIAN users');
    $listedRoles = array_column($listPayload['data'] ?? [], 'role');
    m6Assert(!in_array('ADMIN', $listedRoles, true), 'List excludes ADMIN accounts');
    m6Assert(
        !isset($listPayload['data'][0]['password_hash']),
        'Listed users never expose password_hash'
    );

    // Search by name
    $searchNameRes = $app->handle(Request::create('GET', '/api/v1/users?search=Budi', [], [], $adminAuthHeader));
    m6AssertSame(1, count($searchNameRes->getPayload()['data'] ?? []), 'Search by name finds matching user');
    m6AssertSame($budiId, $searchNameRes->getPayload()['data'][0]['id'] ?? null, 'Name search returns Budi');

    // Search by email
    $searchEmailRes = $app->handle(Request::create('GET', '/api/v1/users?search=sari.tech', [], [], $adminAuthHeader));
    m6AssertSame(1, count($searchEmailRes->getPayload()['data'] ?? []), 'Search by email finds matching user');
    m6AssertSame($sariId, $searchEmailRes->getPayload()['data'][0]['id'] ?? null, 'Email search returns Sari');

    // Role filter
    $filterTechRes = $app->handle(Request::create('GET', '/api/v1/users?role=TECHNICIAN', [], [], $adminAuthHeader));
    $techList = $filterTechRes->getPayload()['data'] ?? [];
    m6AssertSame(2, count($techList), 'Role filter TECHNICIAN returns 2 accounts');
    m6AssertSame(['TECHNICIAN'], array_values(array_unique(array_column($techList, 'role'))), 'Role filter contains only TECHNICIAN');

    // Invalid role filter rejected
    $badFilterRes = $app->handle(Request::create('GET', '/api/v1/users?role=ADMIN', [], [], $adminAuthHeader));
    m6AssertSame(422, $badFilterRes->getStatusCode(), 'Filtering users by ADMIN role returns 422');

    // Pagination
    $page1Res = $app->handle(Request::create('GET', '/api/v1/users?page=1&per_page=2', [], [], $adminAuthHeader));
    $page2Res = $app->handle(Request::create('GET', '/api/v1/users?page=2&per_page=2', [], [], $adminAuthHeader));
    m6AssertSame(2, count($page1Res->getPayload()['data'] ?? []), 'Pagination page 1 returns 2 items');
    m6AssertSame(2, count($page2Res->getPayload()['data'] ?? []), 'Pagination page 2 returns 2 items');
    m6AssertSame(4, $page1Res->getPayload()['meta']['pagination']['total'] ?? null, 'Pagination meta reports total=4');
    m6AssertSame(2, $page1Res->getPayload()['meta']['pagination']['total_pages'] ?? null, 'Pagination meta reports total_pages=2');

    // Detail endpoint
    $detailRes = $app->handle(Request::create('GET', '/api/v1/users/' . $budiId, [], [], $adminAuthHeader));
    m6AssertSame(200, $detailRes->getStatusCode(), 'GET /users/{id} returns 200');
    m6AssertSame('budi.student@umy.ac.id', $detailRes->getPayload()['data']['user']['email'] ?? null, 'GET /users/{id} returns user details');
    m6AssertSame(403, $app->handle(Request::create('GET', '/api/v1/users/' . $adminId, [], [], $adminAuthHeader))->getStatusCode(), 'GET /users/{adminId} rejects viewing Admin (403)');
    m6AssertSame(404, $app->handle(Request::create('GET', '/api/v1/users/99999', [], [], $adminAuthHeader))->getStatusCode(), 'GET /users/99999 returns 404');

    // ---------------------------------------------------------------------
    // 4. PROFILE UPDATE & ROLE SWITCHING (PATCH /api/v1/users/{id})
    // ---------------------------------------------------------------------
    // Update name only (preserve email and role)
    $updNameRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], [
        'name' => 'Budi Santoso',
    ], $adminAuthHeader));
    $updNameUser = $updNameRes->getPayload()['data']['user'] ?? [];
    m6AssertSame(200, $updNameRes->getStatusCode(), 'Update name returns 200');
    m6AssertSame('Budi Santoso', $updNameUser['name'] ?? null, 'Updated name persisted');
    m6AssertSame('budi.student@umy.ac.id', $updNameUser['email'] ?? null, 'Unspecified email preserved');
    m6AssertSame('REPORTER', $updNameUser['role'] ?? null, 'Unspecified role preserved');

    // Update email + switch REPORTER -> TECHNICIAN
    $updSwitchRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], [
        'email' => 'budi.santoso@umy.ac.id',
        'role' => 'TECHNICIAN',
    ], $adminAuthHeader));
    m6AssertSame(200, $updSwitchRes->getStatusCode(), 'Update email & switch REPORTER->TECHNICIAN returns 200');
    m6AssertSame('TECHNICIAN', $updSwitchRes->getPayload()['data']['user']['role'] ?? null, 'Role switched to TECHNICIAN');

    // Switch TECHNICIAN -> REPORTER
    $switchBackRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], [
        'role' => 'REPORTER',
    ], $adminAuthHeader));
    m6AssertSame('REPORTER', $switchBackRes->getPayload()['data']['user']['role'] ?? null, 'Role switched back to REPORTER');

    // Reject ADMIN promotion, existing ADMIN edit, duplicate email, and direct status/deleted_at modification
    m6AssertSame(403, $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], ['role' => 'ADMIN'], $adminAuthHeader))->getStatusCode(), 'Promote user to ADMIN returns 403');
    m6AssertSame(403, $app->handle(Request::create('PATCH', '/api/v1/users/' . $adminId, [], ['name' => 'Hacked Admin'], $adminAuthHeader))->getStatusCode(), 'Modify existing ADMIN returns 403');
    m6AssertSame(409, $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], ['email' => 'rina@umy.ac.id'], $adminAuthHeader))->getStatusCode(), 'Update to duplicate email returns 409');
    m6AssertSame(422, $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], ['is_active' => false], $adminAuthHeader))->getStatusCode(), 'Direct is_active modification in PATCH /users/{id} returns 422');
    m6AssertSame(422, $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId, [], ['deleted_at' => '2026-01-01'], $adminAuthHeader))->getStatusCode(), 'Direct deleted_at modification in PATCH /users/{id} returns 422');

    // ---------------------------------------------------------------------
    // 5. DISABLE / REACTIVATE & REFRESH TOKEN REVOCATION
    // ---------------------------------------------------------------------
    // Budi logs in on two concurrent sessions; Sari logs in on another session
    $budiLogin1 = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'budi.santoso@umy.ac.id',
        'password' => 'BudiPass#2026',
    ]));
    $budiLogin2 = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'budi.santoso@umy.ac.id',
        'password' => 'BudiPass#2026',
    ]));
    $sariLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'sari.tech@umy.ac.id',
        'password' => 'SariPass#2026',
    ]));
    $budiRefresh1 = (string) $budiLogin1->getPayload()['data']['refresh_token'];
    $budiRefresh2 = (string) $budiLogin2->getPayload()['data']['refresh_token'];
    $sariRefresh = (string) $sariLogin->getPayload()['data']['refresh_token'];

    // Disable Budi (REPORTER)
    $disableRepRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId . '/status', [], [
        'is_active' => false,
    ], $adminAuthHeader));
    m6AssertSame(200, $disableRepRes->getStatusCode(), 'Disable REPORTER returns 200');
    m6AssertSame(false, $disableRepRes->getPayload()['data']['user']['is_active'] ?? null, 'User is_active updated to false');

    // All active sessions for Budi must be revoked; Sari's session must stay valid
    m6AssertSame(401, $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $budiRefresh1]))->getStatusCode(), 'Disabled user refresh token 1 revoked');
    m6AssertSame(401, $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $budiRefresh2]))->getStatusCode(), 'Disabled user refresh token 2 revoked');
    $sariRefreshRes = $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $sariRefresh]));
    m6AssertSame(200, $sariRefreshRes->getStatusCode(), 'Other user refresh session preserved after disabling Budi');
    $sariRefreshNew = (string) $sariRefreshRes->getPayload()['data']['refresh_token'];

    // Disable Sari (TECHNICIAN) and verify token revoked
    $disableTechRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $sariId . '/status', [], [
        'is_active' => false,
    ], $adminAuthHeader));
    m6AssertSame(200, $disableTechRes->getStatusCode(), 'Disable TECHNICIAN returns 200');
    m6AssertSame(401, $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $sariRefreshNew]))->getStatusCode(), 'Disabled technician refresh token revoked');

    // Reactivate Budi and verify login succeeds again
    $reactivateRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId . '/status', [], [
        'is_active' => true,
    ], $adminAuthHeader));
    m6AssertSame(200, $reactivateRes->getStatusCode(), 'Reactivate disabled account returns 200');
    m6AssertSame(true, $reactivateRes->getPayload()['data']['user']['is_active'] ?? null, 'Reactivated user is_active is true');

    $budiRelogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'budi.santoso@umy.ac.id',
        'password' => 'BudiPass#2026',
    ]));
    m6AssertSame(200, $budiRelogin->getStatusCode(), 'Reactivated user can log in again');
    $budiReloginRefresh = (string) $budiRelogin->getPayload()['data']['refresh_token'];

    // Reject ADMIN status modification
    m6AssertSame(403, $app->handle(Request::create('PATCH', '/api/v1/users/' . $adminId . '/status', [], ['is_active' => false], $adminAuthHeader))->getStatusCode(), 'Admin status change returns 403');

    // Transactional rollback check on disable failure
    $testPdo->exec(
        "CREATE TRIGGER trg_fail_token_revoke_m6
         BEFORE UPDATE ON auth_tokens
         FOR EACH ROW
         BEGIN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated token revocation failure';
         END"
    );
    $disableRollbackRes = $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId . '/status', [], [
        'is_active' => false,
    ], $adminAuthHeader));
    $testPdo->exec('DROP TRIGGER IF EXISTS trg_fail_token_revoke_m6');
    m6AssertSame(500, $disableRollbackRes->getStatusCode(), 'Simulated token revocation failure aborts disable request');
    $budiActiveAfterRollback = (int) $testPdo->query("SELECT is_active FROM users WHERE id = {$budiId}")->fetchColumn();
    m6AssertSame(1, $budiActiveAfterRollback, 'Transaction rollback preserves is_active=1 when token revocation fails');

    // Verify Budi's token still refreshes before actual soft deletion
    m6AssertSame(200, $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $budiReloginRefresh]))->getStatusCode(), 'Unrevoked token works after rolled-back disable');

    // ---------------------------------------------------------------------
    // 6. SOFT DELETION & ROLLBACK (DELETE /api/v1/users/{id})
    // ---------------------------------------------------------------------
    // Log Sari back in after reactivation so Sari also has an active token to revoke on soft-delete
    $app->handle(Request::create('PATCH', '/api/v1/users/' . $sariId . '/status', [], ['is_active' => true], $adminAuthHeader));
    $sariBeforeDeleteLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'sari.tech@umy.ac.id',
        'password' => 'SariPass#2026',
    ]));
    $sariBeforeDeleteRefresh = (string) $sariBeforeDeleteLogin->getPayload()['data']['refresh_token'];

    // Transactional rollback check on soft-delete failure
    $testPdo->exec(
        "CREATE TRIGGER trg_fail_token_revoke_m6
         BEFORE UPDATE ON auth_tokens
         FOR EACH ROW
         BEGIN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated token revocation failure on delete';
         END"
    );
    $deleteRollbackRes = $app->handle(Request::create('DELETE', '/api/v1/users/' . $sariId, [], [], $adminAuthHeader));
    $testPdo->exec('DROP TRIGGER IF EXISTS trg_fail_token_revoke_m6');
    m6AssertSame(500, $deleteRollbackRes->getStatusCode(), 'Simulated token revocation failure aborts soft-delete request');
    $sariRowAfterRollback = $testPdo->query("SELECT is_active, deleted_at FROM users WHERE id = {$sariId}")->fetch();
    m6AssertSame(1, (int) ($sariRowAfterRollback['is_active'] ?? 0), 'Transaction rollback keeps is_active=1 on failed soft delete');
    m6Assert(
        is_array($sariRowAfterRollback) && array_key_exists('deleted_at', $sariRowAfterRollback) && $sariRowAfterRollback['deleted_at'] === null,
        'Transaction rollback keeps deleted_at=NULL on failed soft delete'
    );

    // Actual soft delete of Reporter (Budi) and Technician (Sari)
    $delBudiRes = $app->handle(Request::create('DELETE', '/api/v1/users/' . $budiId, [], [], $adminAuthHeader));
    m6AssertSame(200, $delBudiRes->getStatusCode(), 'Soft-delete REPORTER returns 200');
    $budiAfterDel = $testPdo->query("SELECT email, is_active, deleted_at FROM users WHERE id = {$budiId}")->fetch();
    m6Assert($budiAfterDel !== false && $budiAfterDel['deleted_at'] !== null, 'Soft-deleted Reporter row preserved with deleted_at set');
    m6AssertSame(0, (int) $budiAfterDel['is_active'], 'Soft-deleted Reporter is marked is_active=0');

    $delSariRes = $app->handle(Request::create('DELETE', '/api/v1/users/' . $sariId, [], [], $adminAuthHeader));
    m6AssertSame(200, $delSariRes->getStatusCode(), 'Soft-delete TECHNICIAN returns 200');
    m6AssertSame(401, $app->handle(Request::create('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $sariBeforeDeleteRefresh]))->getStatusCode(), 'Soft-deleted technician refresh token revoked');

    // Soft-deleted accounts excluded from list and detail
    $listAfterDelRes = $app->handle(Request::create('GET', '/api/v1/users', [], [], $adminAuthHeader));
    m6AssertSame(2, count($listAfterDelRes->getPayload()['data'] ?? []), 'Soft-deleted users excluded from listing');
    m6AssertSame(404, $app->handle(Request::create('GET', '/api/v1/users/' . $budiId, [], [], $adminAuthHeader))->getStatusCode(), 'Soft-deleted user detail returns 404');

    // Email remains permanently reserved
    $reuseRegisterRes = $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reuse Email',
        'email' => 'budi.santoso@umy.ac.id',
        'password' => 'ReusePass#2026',
        'password_confirmation' => 'ReusePass#2026',
    ]));
    m6AssertSame(409, $reuseRegisterRes->getStatusCode(), 'Soft-deleted email remains reserved on public registration (409)');

    $reuseAdminCreateRes = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Reuse Email Admin',
        'email' => 'sari.tech@umy.ac.id',
        'password' => 'ReusePass#2026',
        'role' => 'TECHNICIAN',
    ], $adminAuthHeader));
    m6AssertSame(409, $reuseAdminCreateRes->getStatusCode(), 'Soft-deleted email remains reserved on Admin creation (409)');

    // Reject reactivating soft-deleted account, repeated deletion, and ADMIN deletion
    m6AssertSame(409, $app->handle(Request::create('PATCH', '/api/v1/users/' . $budiId . '/status', [], ['is_active' => true], $adminAuthHeader))->getStatusCode(), 'Reactivating soft-deleted user returns 409');
    m6AssertSame(409, $app->handle(Request::create('DELETE', '/api/v1/users/' . $budiId, [], [], $adminAuthHeader))->getStatusCode(), 'Repeated soft deletion returns 409');
    m6AssertSame(403, $app->handle(Request::create('DELETE', '/api/v1/users/' . $adminId, [], [], $adminAuthHeader))->getStatusCode(), 'Deleting ADMIN account returns 403');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
}

echo sprintf("\nMilestone 6 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
