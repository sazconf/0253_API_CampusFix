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

function m10Assert(bool $condition, string $label): void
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

function m10AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m10Assert(true, $label);
    } else {
        m10Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function m10CreateTempPng(string $path): void
{
    $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
    file_put_contents($path, (string) base64_decode($pngBase64));
}

function m10CleanupDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $target = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($target)) {
            m10CleanupDirectory($target);
        } else {
            @unlink($target);
        }
    }
    @rmdir($dir);
}

$tempUploadDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_uploads_m10_' . uniqid();
$tempFixturesDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_fixtures_m10_' . uniqid();
mkdir($tempFixturesDir, 0775, true);

$_ENV['UPLOAD_BASE_PATH'] = $tempUploadDir;
$_SERVER['UPLOAD_BASE_PATH'] = $tempUploadDir;
Env::load($basePath, false);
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

$testDbName = 'campusfix_test_m10';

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
    $app = new Application($basePath, false);

    // Seed Admin, 2 Reporters, 2 Technicians
    $adminId = (int) (new AdminSeeder($testPdo))->seed('Main Admin', 'admin@campusfix.local', 'AdminPass#2026')['id'];
    $adminHeader = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]))->getPayload()['data']['access_token']];

    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter One',
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));
    $rep1Login = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data'];
    $rep1Id = (int) $rep1Login['user']['id'];
    $rep1Header = ['Authorization' => 'Bearer ' . (string) $rep1Login['access_token']];

    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter Two',
        'email' => 'rep2@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));
    $rep2Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rep2@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data']['access_token']];

    $tech1Id = (int) $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech One',
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader))->getPayload()['data']['user']['id'];
    $tech1Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    $tech2Id = (int) $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech Two',
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader))->getPayload()['data']['user']['id'];
    $tech2Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    $validPng = $tempFixturesDir . DIRECTORY_SEPARATOR . 'proof.png';
    m10CreateTempPng($validPng);
    $validPngBytes = (string) file_get_contents($validPng);

    // Create complaints: c1 (Reporter 1, with photo), c2 (Reporter 1, UNDER_REVIEW), c3 (Admin-created, no photo)
    $c1Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Faulty AC power outlet',
        'description' => 'Sparking outlet near podium.',
        'location' => 'Auditorium A',
    ], $rep1Header, [
        'photo' => [
            'name' => 'complaint.png',
            'type' => 'image/png',
            'tmp_name' => $validPng,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($validPng),
        ],
    ]))->getPayload()['data']['complaint']['id'];

    $c2Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 3,
        'title' => 'Broken lecture chair',
        'description' => 'Chair armrest snapped.',
        'location' => 'Room 204',
    ], $rep1Header))->getPayload()['data']['complaint']['id'];

    $c3Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 4,
        'title' => 'Cracked ceiling tile',
        'description' => 'Water stain and crack in hallway.',
        'location' => 'Admin Wing',
    ], $adminHeader))->getPayload()['data']['complaint']['id'];

    // 1. Forbidden transition checks before assignment
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c2Id}/status", [], ['status' => 'COMPLETED'], $adminHeader))->getStatusCode(), 'Skipping UNDER_REVIEW -> COMPLETED returns 409');
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c2Id}/status", [], ['status' => 'ASSIGNED_IN_PROGRESS'], $adminHeader))->getStatusCode(), 'Direct /status jump UNDER_REVIEW -> ASSIGNED_IN_PROGRESS without assignment returns 409');

    // Close UNDER_REVIEW c2 without remark rejected (422), then close with remark (200)
    m10AssertSame(422, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c2Id}/status", [], ['status' => 'CLOSED'], $adminHeader))->getStatusCode(), 'Closing complaint without remark returns 422');
    $closeC2Res = $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c2Id}/status", [], [
        'status' => 'CLOSED',
        'remark' => 'Duplicate maintenance request already resolved.',
    ], $adminHeader));
    m10AssertSame(200, $closeC2Res->getStatusCode(), 'Admin closes UNDER_REVIEW complaint with mandatory remark (200)');
    m10AssertSame('CLOSED', $closeC2Res->getPayload()['data']['complaint']['status'] ?? null, 'Complaint status set to CLOSED');
    // Terminal CLOSED complaint cannot be reopened
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c2Id}/status", [], ['status' => 'UNDER_REVIEW'], $adminHeader))->getStatusCode(), 'Reopening CLOSED complaint rejected (409)');

    // 2. Assign c1 to Tech 1
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech1Id], $adminHeader));

    // Cannot mark COMPLETED without completion report
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c1Id}/status", [], ['status' => 'COMPLETED'], $adminHeader))->getStatusCode(), 'Marking COMPLETED without completion report returns 409');

    // 3. Completion Report submission rules
    // Missing remark / missing photo / wrong role / unassigned Technician
    m10AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], ['remark' => 'Fixed'], $tech1Header))->getStatusCode(), 'Missing completion photo returns 422');
    m10AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], [], $tech1Header, [
        'photo' => ['name' => 'p.png', 'type' => 'image/png', 'tmp_name' => $validPng, 'error' => UPLOAD_ERR_OK, 'size' => filesize($validPng)],
    ]))->getStatusCode(), 'Missing completion remark returns 422');
    m10AssertSame(403, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], ['remark' => 'Hacked'], $tech2Header, [
        'photo' => ['name' => 'p.png', 'type' => 'image/png', 'tmp_name' => $validPng, 'error' => UPLOAD_ERR_OK, 'size' => filesize($validPng)],
    ]))->getStatusCode(), 'Unassigned Technician 2 cannot submit completion report (403)');
    m10AssertSame(403, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], ['remark' => 'Admin report'], $adminHeader))->getStatusCode(), 'Admin cannot submit completion report (403)');

    // Valid completion report 1 by assigned Tech 1
    $report1Res = $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], [
        'remark' => 'Replaced burnt power socket and tested circuit.',
    ], $tech1Header, [
        'photo' => ['name' => 'proof1.png', 'type' => 'image/png', 'tmp_name' => $validPng, 'error' => UPLOAD_ERR_OK, 'size' => filesize($validPng)],
    ]));
    $report1 = $report1Res->getPayload()['data']['completion_report'] ?? [];
    $report1Id = (int) ($report1['id'] ?? 0);
    m10AssertSame(201, $report1Res->getStatusCode(), 'Assigned Technician submits completion report 1 (201)');
    m10AssertSame('PENDING', $report1['review_status'] ?? null, 'New completion report starts as PENDING');
    m10AssertSame("/api/v1/completion-reports/{$report1Id}/photo", $report1['photo_url'] ?? null, 'Completion report exposes protected API photo_url');
    m10Assert(!isset($report1['photo_path']), 'Completion report hides raw photo_path');

    // Status MUST NOT automatically change on report submission
    $c1StatusAfterReport = (string) $testPdo->query("SELECT status FROM complaints WHERE id = {$c1Id}")->fetchColumn();
    m10AssertSame('ASSIGNED_IN_PROGRESS', $c1StatusAfterReport, 'Submitting completion report keeps complaint status ASSIGNED_IN_PROGRESS');

    // Admin notified of completion report
    $admReportNotifs = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$adminId} AND title = 'Completion Report Submitted'")->fetchColumn();
    m10AssertSame(1, $admReportNotifs, 'Admin notified when completion report is submitted');

    // 4. Admin requests Rework -> keeps ASSIGNED_IN_PROGRESS, NO status history added, notifies Tech 1
    m10AssertSame(422, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/rework", [], [], $adminHeader))->getStatusCode(), 'Rework without remark returns 422');
    m10AssertSame(403, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/rework", [], ['remark' => 'Redo'], $tech1Header))->getStatusCode(), 'Technician cannot call /rework (403)');

    $histBeforeRework = (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$c1Id}")->fetchColumn();
    $reworkRes = $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/rework", [], [
        'remark' => 'Please also include breaker panel voltage check photo.',
    ], $adminHeader));
    m10AssertSame(200, $reworkRes->getStatusCode(), 'Admin requests rework with remark (200)');
    m10AssertSame('REWORK_REQUESTED', $reworkRes->getPayload()['data']['completion_report']['review_status'] ?? null, 'Report review_status updated to REWORK_REQUESTED');
    m10AssertSame('ASSIGNED_IN_PROGRESS', $reworkRes->getPayload()['data']['complaint_status'] ?? null, 'Rework keeps complaint ASSIGNED_IN_PROGRESS');
    m10AssertSame($histBeforeRework, (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$c1Id}")->fetchColumn(), 'Rework creates zero false status history rows');
    $techReworkNotifs = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c1Id} AND user_id = {$tech1Id} AND title = 'Rework Requested'")->fetchColumn();
    m10AssertSame(1, $techReworkNotifs, 'Assigned Technician notified on rework request');

    // Cannot approve COMPLETED while latest report is REWORK_REQUESTED and no new PENDING report exists
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c1Id}/status", [], ['status' => 'COMPLETED'], $adminHeader))->getStatusCode(), 'Cannot mark COMPLETED while only REWORK_REQUESTED report exists (409)');

    // 5. Technician submits second completion report after rework (both preserved chronologically)
    $report2Res = $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], [
        'remark' => 'Re-tested breaker panel; voltage steady at 220V.',
    ], $tech1Header, [
        'photo' => ['name' => 'proof2.png', 'type' => 'image/png', 'tmp_name' => $validPng, 'error' => UPLOAD_ERR_OK, 'size' => filesize($validPng)],
    ]));
    $report2Id = (int) ($report2Res->getPayload()['data']['completion_report']['id'] ?? 0);
    m10AssertSame(201, $report2Res->getStatusCode(), 'Technician submits second completion report after rework (201)');

    $listReportsRes = $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/completion-reports", [], [], $rep1Header));
    $allReports = $listReportsRes->getPayload()['data'] ?? [];
    m10AssertSame(200, $listReportsRes->getStatusCode(), 'Owning Reporter views completion reports (200)');
    m10AssertSame(2, count($allReports), 'Both historical completion reports are preserved');
    m10AssertSame($report1Id, $allReports[0]['id'] ?? null, 'First report preserved first chronologically');
    m10AssertSame($report2Id, $allReports[1]['id'] ?? null, 'Second report follows chronologically');
    m10AssertSame(403, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/completion-reports", [], [], $rep2Header))->getStatusCode(), 'Other Reporter cannot view completion reports (403)');
    m10AssertSame(403, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/completion-reports", [], [], $tech2Header))->getStatusCode(), 'Unassigned Technician cannot view completion reports (403)');

    // 6. Admin approves completion report 2 and marks complaint COMPLETED
    $completeRes = $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c1Id}/status", [], [
        'status' => 'COMPLETED',
        'remark' => 'Verified safe and operational.',
    ], $adminHeader));
    m10AssertSame(200, $completeRes->getStatusCode(), 'Admin marks complaint COMPLETED after pending report (200)');
    m10AssertSame('COMPLETED', $completeRes->getPayload()['data']['complaint']['status'] ?? null, 'Complaint status transitioned to COMPLETED');
    m10AssertSame('APPROVED', $completeRes->getPayload()['data']['complaint']['completion_reports'][1]['review_status'] ?? null, 'Pending completion report approved');
    m10AssertSame('REWORK_REQUESTED', $completeRes->getPayload()['data']['complaint']['completion_reports'][0]['review_status'] ?? null, 'Prior rework report stays REWORK_REQUESTED');

    // Terminal COMPLETED protection
    m10AssertSame(409, $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c1Id}/status", [], ['status' => 'CLOSED', 'remark' => 'Too late'], $adminHeader))->getStatusCode(), 'Terminal COMPLETED complaint rejects status change to CLOSED (409)');
    m10AssertSame(409, $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/rework", [], ['remark' => 'Too late'], $adminHeader))->getStatusCode(), 'Terminal COMPLETED complaint rejects rework (409)');

    // History check & isolation
    $historyRes = $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/history", [], [], $rep1Header));
    $historyItems = $historyRes->getPayload()['data'] ?? [];
    m10AssertSame(200, $historyRes->getStatusCode(), 'Owning Reporter views status history (200)');
    m10AssertSame(['UNDER_REVIEW', 'ASSIGNED_IN_PROGRESS', 'COMPLETED'], array_column($historyItems, 'new_status'), 'Status history records exact 3 lifecycle transitions');
    m10AssertSame(403, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/history", [], [], $rep2Header))->getStatusCode(), 'Other Reporter blocked from complaint history (403)');

    // 7. Authenticated private image serving & path traversal protection
    m10AssertSame(401, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/photo"))->getStatusCode(), 'Unauthenticated complaint photo request returns 401');
    m10AssertSame(403, $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/photo", [], [], $rep2Header))->getStatusCode(), 'Unauthorized Reporter complaint photo request returns 403');
    m10AssertSame(403, $app->handle(Request::create('GET', "/api/v1/completion-reports/{$report2Id}/photo", [], [], $tech2Header))->getStatusCode(), 'Unassigned Technician completion photo request returns 403');

    $cPhotoRes = $app->handle(Request::create('GET', "/api/v1/complaints/{$c1Id}/photo", [], [], $rep1Header));
    m10AssertSame(200, $cPhotoRes->getStatusCode(), 'Authorized Reporter streams complaint photo (200)');
    m10AssertSame('image/png', $cPhotoRes->getHeaders()['Content-Type'] ?? null, 'Complaint photo sets image/png Content-Type');
    m10AssertSame('nosniff', $cPhotoRes->getHeaders()['X-Content-Type-Options'] ?? null, 'Complaint photo sets X-Content-Type-Options: nosniff');
    m10AssertSame($validPngBytes, $cPhotoRes->getRawBody(), 'Complaint photo returns exact stored PNG binary');

    $rPhotoRes = $app->handle(Request::create('GET', "/api/v1/completion-reports/{$report2Id}/photo", [], [], $adminHeader));
    m10AssertSame(200, $rPhotoRes->getStatusCode(), 'Admin streams completion report photo (200)');
    m10AssertSame($validPngBytes, $rPhotoRes->getRawBody(), 'Completion report photo returns exact stored PNG binary');

    // Missing photo & traversal guard
    m10AssertSame(404, $app->handle(Request::create('GET', "/api/v1/complaints/{$c3Id}/photo", [], [], $adminHeader))->getStatusCode(), 'Complaint without photo returns 404');
    $testPdo->exec("UPDATE complaints SET photo_path = '../../.env' WHERE id = {$c3Id}");
    m10AssertSame(404, $app->handle(Request::create('GET', "/api/v1/complaints/{$c3Id}/photo", [], [], $adminHeader))->getStatusCode(), 'Path traversal photo_path is blocked with 404');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    m10CleanupDirectory($tempUploadDir);
    m10CleanupDirectory($tempFixturesDir);
}

echo sprintf("\nMilestone 10 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
