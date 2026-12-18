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

function m11Assert(bool $condition, string $label): void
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

function m11AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m11Assert(true, $label);
    } else {
        m11Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function m11CreateTempPng(string $path): void
{
    $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
    file_put_contents($path, (string) base64_decode($pngBase64));
}

function m11CleanupDirectory(string $dir): void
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
            m11CleanupDirectory($target);
        } else {
            @unlink($target);
        }
    }
    @rmdir($dir);
}

$tempUploadDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_uploads_m11_' . uniqid();
$tempFixturesDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_fixtures_m11_' . uniqid();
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

$testDbName = 'campusfix_test_m11';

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

    // Seed 2 active Admins, 2 Reporters, 2 Technicians
    (new AdminSeeder($testPdo))->seed('Admin One', 'admin1@campusfix.local', 'AdminPass#2026');
    (new AdminSeeder($testPdo))->seed('Admin Two', 'admin2@campusfix.local', 'AdminPass#2026');

    $admin1Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin1@campusfix.local',
        'password' => 'AdminPass#2026',
    ]))->getPayload()['data']['access_token']];
    $admin2Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin2@campusfix.local',
        'password' => 'AdminPass#2026',
    ]))->getPayload()['data']['access_token']];

    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter One',
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));
    $rep1Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rep1@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data']['access_token']];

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
    ], $admin1Header))->getPayload()['data']['user']['id'];
    $tech1Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    $tech2Id = (int) $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech Two',
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $admin1Header))->getPayload()['data']['user']['id'];
    $tech2Header = ['Authorization' => 'Bearer ' . (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech2@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token']];

    $pngPath = $tempFixturesDir . DIRECTORY_SEPARATOR . 'completion.png';
    m11CreateTempPng($pngPath);

    // 1. Unauthenticated guard checks
    m11AssertSame(401, $app->handle(Request::create('GET', '/api/v1/notifications'))->getStatusCode(), 'Unauthenticated GET /notifications returns 401');
    m11AssertSame(401, $app->handle(Request::create('PATCH', '/api/v1/notifications/1/read'))->getStatusCode(), 'Unauthenticated PATCH /notifications/1/read returns 401');
    m11AssertSame(401, $app->handle(Request::create('GET', '/api/v1/dashboard'))->getStatusCode(), 'Unauthenticated GET /dashboard returns 401');

    // 2. Execute end-to-end business actions across complaints to populate notifications & dashboard counts:
    // - c1 (Reporter 1): submitted -> assigned Tech1 -> reassigned Tech2 -> completion report -> COMPLETED
    $c1Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Projector lamp burnt out',
        'description' => 'Classroom projector shows no signal.',
        'location' => 'Room E201',
    ], $rep1Header))->getPayload()['data']['complaint']['id'];

    // - c2 (Reporter 1): submitted -> assigned Tech1 -> completion report -> rework -> stays ASSIGNED_IN_PROGRESS
    $c2Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 2,
        'title' => 'Broken restroom tap',
        'description' => 'Water running continuously.',
        'location' => 'Building F 1F',
    ], $rep1Header))->getPayload()['data']['complaint']['id'];

    // - c3 (Reporter 1): left UNDER_REVIEW
    $c3Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 5,
        'title' => 'Overflowing trash bin',
        'description' => 'Corridor bin needs clearing.',
        'location' => 'Cafeteria Terrace',
    ], $rep1Header))->getPayload()['data']['complaint']['id'];

    // - c4 (Reporter 2): submitted -> CLOSED directly with remark
    $c4Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 3,
        'title' => 'Loose cabinet hinge',
        'description' => 'Storage door loose.',
        'location' => 'Admin Annex',
    ], $rep2Header))->getPayload()['data']['complaint']['id'];
    $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c4Id}/status", [], [
        'status' => 'CLOSED',
        'remark' => 'Already repaired during routine check.',
    ], $admin1Header));

    // - c5 (Admin-created, reporter_id = NULL): assigned Tech1 -> completion report -> COMPLETED (must NOT notify any Reporter)
    $c5Id = (int) $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 4,
        'title' => 'Stairwell handrail loose',
        'description' => 'Bolts need tightening.',
        'location' => 'Library Stairs',
    ], $admin1Header))->getPayload()['data']['complaint']['id'];

    $repNotifBeforeNullComplaint = (int) $testPdo->query('SELECT COUNT(*) FROM notifications WHERE complaint_id IS NOT NULL AND user_id IN (SELECT id FROM users WHERE role = "REPORTER")')->fetchColumn();

    // Assign & complete c1
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech1Id], $admin1Header));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $tech2Id], $admin1Header));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/completion-report", [], ['remark' => 'Replaced lamp bulb'], $tech2Header, [
        'photo' => ['name' => 'p.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngPath)],
    ]));
    $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c1Id}/status", [], ['status' => 'COMPLETED', 'remark' => 'Approved'], $admin1Header));

    // Assign c2 to Tech1 & submit report & request rework
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/assign", [], ['technician_id' => $tech1Id], $admin1Header));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/completion-report", [], ['remark' => 'Tightened valve'], $tech1Header, [
        'photo' => ['name' => 'p2.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngPath)],
    ]));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/rework", [], ['remark' => 'Valve still drips slightly'], $admin1Header));

    // Assign c5 (reporter_id = NULL) to Tech1 -> report -> COMPLETED
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c5Id}/assign", [], ['technician_id' => $tech1Id], $admin1Header));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c5Id}/completion-report", [], ['remark' => 'Secured handrail'], $tech1Header, [
        'photo' => ['name' => 'p3.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngPath)],
    ]));
    $app->handle(Request::create('PATCH', "/api/v1/complaints/{$c5Id}/status", [], ['status' => 'COMPLETED'], $admin1Header));

    // Verify Admin-created complaint (reporter_id = NULL) generated ZERO Reporter notifications
    $c5ReporterNotifs = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$c5Id} AND user_id IN (SELECT id FROM users WHERE role = 'REPORTER')")->fetchColumn();
    m11AssertSame(0, $c5ReporterNotifs, 'Admin-created complaint with NULL reporter_id creates zero Reporter notifications');

    // 3. Notification retrieval, ordering, pagination & mark-as-read
    $admin1NotifRes = $app->handle(Request::create('GET', '/api/v1/notifications?page=1&per_page=5', [], [], $admin1Header));
    $admin2NotifRes = $app->handle(Request::create('GET', '/api/v1/notifications?page=1&per_page=20', [], [], $admin2Header));
    m11AssertSame(200, $admin1NotifRes->getStatusCode(), 'Admin 1 retrieves notifications (200)');
    // 5 new complaints + 3 completion reports = 8 notifications for each active Admin
    m11AssertSame(8, $admin1NotifRes->getPayload()['meta']['pagination']['total'] ?? null, 'Admin 1 received all 8 complaint + completion-report notifications');
    m11AssertSame(8, $admin2NotifRes->getPayload()['meta']['pagination']['total'] ?? null, 'Admin 2 received all 8 notifications independently');
    m11AssertSame(5, count($admin1NotifRes->getPayload()['data'] ?? []), 'Notification pagination honors per_page=5');

    $rep1NotifRes = $app->handle(Request::create('GET', '/api/v1/notifications', [], [], $rep1Header));
    $rep1Notifs = $rep1NotifRes->getPayload()['data'] ?? [];
    // c1 assigned + c1 completed + c2 assigned = 3 notifications
    m11AssertSame(3, count($rep1Notifs), 'Reporter 1 sees exact 3 own status-change notifications');
    m11AssertSame(3, $rep1NotifRes->getPayload()['meta']['unread_count'] ?? null, 'Reporter 1 unread_count is 3');
    m11Assert($rep1Notifs[0]['id'] > $rep1Notifs[1]['id'], 'Notifications ordered newest first');

    $targetNotifId = (int) $rep1Notifs[0]['id'];
    // Cross-user mark-read rejected (404 without leaking existence)
    m11AssertSame(404, $app->handle(Request::create('PATCH', "/api/v1/notifications/{$targetNotifId}/read", [], [], $rep2Header))->getStatusCode(), 'Another user marking Reporter 1 notification read returns 404');

    // Reporter 1 marks own notification read + idempotency check
    $markRead1 = $app->handle(Request::create('PATCH', "/api/v1/notifications/{$targetNotifId}/read", [], [], $rep1Header));
    $readAt1 = $markRead1->getPayload()['data']['notification']['read_at'] ?? null;
    m11AssertSame(200, $markRead1->getStatusCode(), 'Owner marks notification read (200)');
    m11AssertSame(true, $markRead1->getPayload()['data']['notification']['is_read'] ?? null, 'Notification is_read updated to true');
    m11Assert(is_string($readAt1) && $readAt1 !== '', 'Notification read_at timestamp populated');

    $markReadRepeat = $app->handle(Request::create('PATCH', "/api/v1/notifications/{$targetNotifId}/read", [], [], $rep1Header));
    m11AssertSame(200, $markReadRepeat->getStatusCode(), 'Repeated mark-as-read is idempotent (200)');
    m11AssertSame($readAt1, $markReadRepeat->getPayload()['data']['notification']['read_at'] ?? null, 'Repeated mark-as-read preserves original read_at');
    m11AssertSame(2, $app->handle(Request::create('GET', '/api/v1/notifications', [], [], $rep1Header))->getPayload()['meta']['unread_count'] ?? null, 'Unread count decremented to 2');

    // Verify Tech 1 received assignment(c1), unassignment(c1), assignment(c2), rework(c2), assignment(c5) = 5 notifications
    $tech1NotifsRes = $app->handle(Request::create('GET', '/api/v1/notifications', [], [], $tech1Header));
    m11AssertSame(5, count($tech1NotifsRes->getPayload()['data'] ?? []), 'Tech 1 received 5 task/unassign/rework notifications');

    // 4. Role-specific Dashboards (GET /api/v1/dashboard)
    // Reporter 1 owns 3 complaints: c1 COMPLETED, c2 ASSIGNED_IN_PROGRESS, c3 UNDER_REVIEW, 0 CLOSED
    $repDash = $app->handle(Request::create('GET', '/api/v1/dashboard', [], [], $rep1Header));
    $repDashData = $repDash->getPayload()['data'] ?? [];
    m11AssertSame(200, $repDash->getStatusCode(), 'Reporter dashboard returns 200');
    m11AssertSame('REPORTER', $repDashData['role'] ?? null, 'Reporter dashboard returns REPORTER role');
    m11AssertSame([
        'total' => 3,
        'under_review' => 1,
        'assigned_in_progress' => 1,
        'completed' => 1,
        'closed' => 0,
    ], $repDashData['counts'] ?? null, 'Reporter 1 dashboard reflects exact own complaint counts');
    m11AssertSame(3, count($repDashData['recent_complaints'] ?? []), 'Reporter 1 recent_complaints scoped strictly to own 3 complaints');

    // Reporter 2 owns 1 CLOSED complaint (c4)
    $rep2DashData = $app->handle(Request::create('GET', '/api/v1/dashboard', [], [], $rep2Header))->getPayload()['data'] ?? [];
    m11AssertSame([
        'total' => 1,
        'under_review' => 0,
        'assigned_in_progress' => 0,
        'completed' => 0,
        'closed' => 1,
    ], $rep2DashData['counts'] ?? null, 'Reporter 2 dashboard shows only own CLOSED complaint');

    // Admin sees system-wide 5 complaints (1 under_review, 1 in_progress, 2 completed, 1 closed) & 4 eligible users (2 reporters, 2 techs)
    $adminDash = $app->handle(Request::create('GET', '/api/v1/dashboard', [], [], $admin1Header));
    $adminDashData = $adminDash->getPayload()['data'] ?? [];
    m11AssertSame(200, $adminDash->getStatusCode(), 'Admin dashboard returns 200');
    m11AssertSame([
        'total' => 5,
        'under_review' => 1,
        'assigned_in_progress' => 1,
        'completed' => 2,
        'closed' => 1,
    ], $adminDashData['counts'] ?? null, 'Admin dashboard shows accurate system-wide complaint counts');
    m11AssertSame([
        'total_eligible_users' => 4,
        'reporters' => 2,
        'technicians' => 2,
        'active_users' => 4,
    ], $adminDashData['users'] ?? null, 'Admin dashboard shows accurate eligible user counts excluding Admins');
    m11AssertSame(5, count($adminDashData['recent_complaints'] ?? []), 'Admin recent_complaints includes up to 5 recent complaints');

    // Technician 1 has: c2 active ASSIGNED_IN_PROGRESS (with rework_requested=1), c5 COMPLETED (approved_reports=1), c1 reassigned away
    $tech1Dash = $app->handle(Request::create('GET', '/api/v1/dashboard', [], [], $tech1Header));
    $tech1DashData = $tech1Dash->getPayload()['data'] ?? [];
    m11AssertSame(200, $tech1Dash->getStatusCode(), 'Technician dashboard returns 200');
    m11AssertSame([
        'active_assigned_tasks' => 1,
        'completed_tasks' => 1,
        'closed_tasks' => 0,
        'total_reports_submitted' => 2,
        'pending_reports' => 0,
        'approved_reports' => 1,
        'rework_requested' => 1,
    ], $tech1DashData['counts'] ?? null, 'Technician 1 dashboard reflects accurate task & report counts');
    m11AssertSame(1, count($tech1DashData['recent_tasks'] ?? []), 'Technician 1 recent_tasks contains only active c2');
    m11AssertSame($c2Id, $tech1DashData['recent_tasks'][0]['id'] ?? null, 'Technician 1 recent task is c2');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    m11CleanupDirectory($tempUploadDir);
    m11CleanupDirectory($tempFixturesDir);
}

echo sprintf("\nMilestone 11 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
