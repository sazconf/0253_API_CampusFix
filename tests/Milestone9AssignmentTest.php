<?php

declare(strict_types=1);

use App\Application;
use App\Database\AdminSeeder;
use App\Database\CategorySeeder;
use App\Database\MigrationRunner;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Request;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function m9Assert(bool $condition, string $label): void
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

function m9AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m9Assert(true, $label);
    } else {
        m9Assert(false, sprintf(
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

$testDbName = 'campusfix_test_m9';

try {
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    $serverPdo->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $testDbConfig = $dbConfig;
    $testDbConfig['database'] = $testDbName;
    $testPdo = Database::createConnection($testDbConfig);

    $runner = new MigrationRunner($testPdo, $basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    $runner->migrate();
    (new CategorySeeder($testPdo))->seed();

    Database::setConnection($testPdo);
    $app = new Application($basePath, true);

    (new AdminSeeder($testPdo))->seed('Main Admin', 'admin@campusfix.local', 'AdminPass#2026');
    $adminJwt = (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]))->getPayload()['data']['access_token'];
    $adminHeader = ['Authorization' => 'Bearer ' . $adminJwt];

    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter One',
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));
    $repLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data'];
    $repId = (int) $repLogin['user']['id'];
    $repHeader = ['Authorization' => 'Bearer ' . (string) $repLogin['access_token']];

    $tech1Res = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech One',
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader));
    $tech1Id = (int) $tech1Res->getPayload()['data']['user']['id'];
    $tech1Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    $tech2Res = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech Two',
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader));
    $tech2Id = (int) $tech2Res->getPayload()['data']['user']['id'];
    $tech2Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    // Disabled technician & soft-deleted technician
    $disabledTechId = (int) $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Inactive Tech',
        'email' => 'inactive.tech@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader))->getPayload()['data']['user']['id'];
    $app->handle(Request::create('PATCH', '/api/v1/users/' . $disabledTechId . '/status', [], ['is_active' => false], $adminHeader));

    $deletedTechId = (int) $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Deleted Tech',
        'email' => 'deleted.tech@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader))->getPayload()['data']['user']['id'];
    $app->handle(Request::create('DELETE', '/api/v1/users/' . $deletedTechId, [], [], $adminHeader));

    // Create 1 Reporter complaint and 1 Admin complaint
    $c1Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Lab electrical outage',
        'description' => 'Breaker tripped in Lab C.',
        'location' => 'Lab C',
    ], $repHeader))->getPayload()['data']['complaint']['id'];

    $c2Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 2,
        'title' => 'Main pipe leakage',
        'description' => 'Faucet damaged in restroom.',
        'location' => 'Building B 1F',
    ], $adminHeader))->getPayload()['data']['complaint']['id'];

    // 1. Authorization checks on assign & technician tasks
    m9AssertSame(401, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech1Id]))->getStatusCode(), 'Unauthenticated assign returns 401');
    m9AssertSame(403, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech1Id], $repHeader))->getStatusCode(), 'Reporter assign returns 403');
    m9AssertSame(403, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech1Id], $tech1Header))->getStatusCode(), 'Technician assign returns 403');

    m9AssertSame(401, $app->handle(Request::create('GET', '/api/v1/technician/tasks'))->getStatusCode(), 'Unauthenticated GET /technician/tasks returns 401');
    m9AssertSame(403, $app->handle(Request::create('GET', '/api/v1/technician/tasks', [], [], $repHeader))->getStatusCode(), 'Reporter GET /technician/tasks returns 403');
    m9AssertSame(403, $app->handle(Request::create('GET', '/api/v1/technician/tasks', [], [], $adminHeader))->getStatusCode(), 'Admin GET /technician/tasks returns 403');

    // 2. First assignment by Admin
    $assign1Res = $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], [
        'technician_id' => $tech1Id,
    ], $adminHeader));
    $assign1Data = $assign1Res->getPayload()['data'] ?? [];
    m9AssertSame(200, $assign1Res->getStatusCode(), 'Admin first assignment returns 200');
    m9AssertSame(false, $assign1Data['reassigned'] ?? null, 'First assignment reports reassigned=false');
    m9AssertSame('ASSIGNED_IN_PROGRESS', $assign1Data['complaint']['status'] ?? null, 'Complaint transitions UNDER_REVIEW -> ASSIGNED_IN_PROGRESS');
    m9AssertSame($tech1Id, $assign1Data['complaint']['assignment']['technician_id'] ?? null, 'Complaint shows current Technician assignment');
    m9AssertSame(1, (int) $testPdo->query("SELECT COUNT(*) FROM assignments WHERE complaint_id = {$c1Id}")->fetchColumn(), 'Only 1 assignment row exists for complaint');

    $histCount = (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$c1Id} AND old_status = 'UNDER_REVIEW' AND new_status = 'ASSIGNED_IN_PROGRESS'")->fetchColumn();
    m9AssertSame(1, $histCount, 'Status history records UNDER_REVIEW -> ASSIGNED_IN_PROGRESS');
    $repNotifCount = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$repId}")->fetchColumn();
    m9AssertSame(1, $repNotifCount, 'Reporter notified on assignment transition');
    $tech1NotifCount = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$tech1Id}")->fetchColumn();
    m9AssertSame(1, $tech1NotifCount, 'Assigned Technician 1 notified');

    // 3. Reassignment updates same row in place and notifies both previous and new Technician
    $reassignRes = $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], [
        'technician_id' => $tech2Id,
    ], $adminHeader));
    m9AssertSame(200, $reassignRes->getStatusCode(), 'Admin reassignment returns 200');
    m9AssertSame(true, $reassignRes->getPayload()['data']['reassigned'] ?? null, 'Reassignment reports reassigned=true');
    m9AssertSame($tech2Id, $reassignRes->getPayload()['data']['complaint']['assignment']['technician_id'] ?? null, 'Assignment updated in place to Tech 2');
    m9AssertSame(1, (int) $testPdo->query("SELECT COUNT(*) FROM assignments WHERE complaint_id = {$c1Id}")->fetchColumn(), 'Assignment row count stays 1 after reassignment');

    $tech1AfterReassignNotifs = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$tech1Id}")->fetchColumn();
    $tech2AfterReassignNotifs = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$tech2Id}")->fetchColumn();
    m9AssertSame(2, $tech1AfterReassignNotifs, 'Previous Technician receives unassignment notification');
    m9AssertSame(1, $tech2AfterReassignNotifs, 'New Technician receives assignment notification');

    // Assign Admin-created complaint c2 to Tech 1 (verify no Reporter notification crash / 0 Reporter notifs)
    $assignC2Res = $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/assign", [], [
        'technician_id' => $tech1Id,
    ], $adminHeader));
    m9AssertSame(200, $assignC2Res->getStatusCode(), 'Admin-created complaint with NULL reporter_id assigns cleanly');

    // 4. Reject invalid Technicians & terminal complaints
    m9AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $repId], $adminHeader))->getStatusCode(), 'Assigning REPORTER role rejected (422)');
    m9AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $disabledTechId], $adminHeader))->getStatusCode(), 'Assigning inactive Technician rejected (422)');
    m9AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $deletedTechId], $adminHeader))->getStatusCode(), 'Assigning soft-deleted Technician rejected (422)');
    m9AssertSame(404, $app->handle(Request::create('POST', '/api/v1/complaints/99999/assign', [], ['technician_id' => $tech1Id], $adminHeader))->getStatusCode(), 'Assigning missing complaint returns 404');

    // Mark c2 COMPLETED directly in DB temporarily for terminal rejection check & active task exclusion
    $testPdo->exec("UPDATE complaints SET status = 'COMPLETED' WHERE id = {$c2Id}");
    m9AssertSame(409, $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/assign", [], ['technician_id' => $tech2Id], $adminHeader))->getStatusCode(), 'Assigning terminal COMPLETED complaint returns 409');

    // 5. Technician task isolation & detail scope
    $tech2Tasks = $app->handle(Request::create('GET', '/api/v1/technician/tasks', [], [], $tech2Header));
    $tech2Items = $tech2Tasks->getPayload()['data'] ?? [];
    m9AssertSame(200, $tech2Tasks->getStatusCode(), 'Tech 2 lists assigned tasks (200)');
    m9AssertSame(1, count($tech2Items), 'Tech 2 sees only their 1 active task');
    m9AssertSame($c1Id, $tech2Items[0]['id'] ?? null, 'Tech 2 sees reassigned complaint c1');
    m9Assert(isset($tech2Items[0]['category']['name']), 'Task item includes complaint category information');

    $tech1Tasks = $app->handle(Request::create('GET', '/api/v1/technician/tasks', [], [], $tech1Header));
    m9AssertSame(0, count($tech1Tasks->getPayload()['data'] ?? []), 'Tech 1 excludes c1 (reassigned) and c2 (COMPLETED)');

    m9AssertSame(200, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}", [], [], $tech2Header))->getStatusCode(), 'Assigned Tech 2 can view complaint detail');
    m9AssertSame(403, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}", [], [], $tech1Header))->getStatusCode(), 'Previously assigned Tech 1 cannot view complaint c1 after reassignment (403)');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
}

echo sprintf("\nMilestone 9 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
