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

function m8Assert(bool $condition, string $label): void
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

function m8AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m8Assert(true, $label);
    } else {
        m8Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function createTempPng(string $path): void
{
    $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
    file_put_contents($path, (string) base64_decode($pngBase64));
}

function cleanupDirectory(string $dir): void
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
            cleanupDirectory($target);
        } else {
            @unlink($target);
        }
    }
    @rmdir($dir);
}

$tempUploadDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_uploads_m8_' . uniqid();
$tempFixturesDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_fixtures_m8_' . uniqid();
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

$testDbName = 'campusfix_test_m8';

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

    // Seed Admin, 2 Reporters, 1 Technician
    $adminSeed = (new AdminSeeder($testPdo))->seed('Main Admin', 'admin@campusfix.local', 'AdminPass#2026');
    $adminId = (int) $adminSeed['id'];
    $adminJwt = (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]))->getPayload()['data']['access_token'];
    $adminHeader = ['Authorization' => 'Bearer ' . $adminJwt];

    // Admin 2 to confirm all active Admins get notified
    $admin2Seed = (new AdminSeeder($testPdo))->seed('Second Admin', 'admin2@campusfix.local', 'AdminPass#2026');
    $admin2Id = (int) $admin2Seed['id'];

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
    $rep2Login = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rep2@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data'];
    $rep2Id = (int) $rep2Login['user']['id'];
    $rep2Header = ['Authorization' => 'Bearer ' . (string) $rep2Login['access_token']];

    $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech One',
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader));
    $techLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tech1@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data'];
    $techHeader = ['Authorization' => 'Bearer ' . (string) $techLogin['access_token']];

    // Prepare valid & invalid upload fixtures
    $validPng = $tempFixturesDir . DIRECTORY_SEPARATOR . 'valid.png';
    createTempPng($validPng);
    $fakeImage = $tempFixturesDir . DIRECTORY_SEPARATOR . 'fake.png';
    file_put_contents($fakeImage, '<?php echo "not an image"; ?>');
    $oversizeImage = $tempFixturesDir . DIRECTORY_SEPARATOR . 'huge.png';
    file_put_contents($oversizeImage, str_repeat('A', 5242890));

    // 1. Unauthenticated & Technician restrictions
    m8AssertSame(401, $app->handle(Request::create('GET', '/api/v1/complaints'))->getStatusCode(), 'Unauthenticated GET /complaints returns 401');
    m8AssertSame(403, $app->handle(Request::create('POST', '/api/v1/complaints', [], ['category_id' => 1, 'title' => 'T', 'description' => 'Desc', 'location' => 'L'], $techHeader))->getStatusCode(), 'Technician cannot submit complaint (403)');
    m8AssertSame(403, $app->handle(Request::create('GET', '/api/v1/complaints', [], [], $techHeader))->getStatusCode(), 'Technician cannot list all complaints via /complaints (403)');

    // 2. Reporter submits complaint WITH valid PNG photo
    $repCreateRes = $app->handle(Request::create(
        'POST',
        '/api/v1/complaints',
        [],
        [
            'category_id' => 1,
            'title' => 'Broken corridor lamp',
            'description' => 'Ceiling LED tube flickering on 2nd floor.',
            'location' => 'Engineering Building 2F',
        ],
        $rep1Header,
        [
            'photo' => [
                'name' => 'lamp.png',
                'type' => 'image/png',
                'tmp_name' => $validPng,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($validPng),
            ],
        ]
    ));
    $repComplaint = $repCreateRes->getPayload()['data']['complaint'] ?? [];
    $repComplaintId = (int) ($repComplaint['id'] ?? 0);
    m8AssertSame(201, $repCreateRes->getStatusCode(), 'Reporter creates complaint with optional photo (201)');
    m8AssertSame($rep1Id, $repComplaint['reporter_id'] ?? null, 'Complaint records authenticated reporter_id');
    m8Assert(
        array_key_exists('created_by_admin_id', $repComplaint) && $repComplaint['created_by_admin_id'] === null,
        'Reporter complaint sets created_by_admin_id=NULL'
    );
    m8AssertSame('UNDER_REVIEW', $repComplaint['status'] ?? null, 'Initial complaint status is UNDER_REVIEW');
    m8AssertSame(true, $repComplaint['has_photo'] ?? null, 'Complaint reports has_photo=true');
    m8AssertSame("/api/v1/complaints/{$repComplaintId}/photo", $repComplaint['photo_url'] ?? null, 'Complaint exposes API photo URL instead of raw path');
    m8Assert(!isset($repComplaint['photo_path']), 'Raw server photo_path is never exposed in JSON');

    $storedRelPath = (string) $testPdo->query("SELECT photo_path FROM complaints WHERE id = {$repComplaintId}")->fetchColumn();
    m8Assert(str_starts_with($storedRelPath, 'complaints/') && is_file($tempUploadDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedRelPath)), 'Uploaded complaint photo is saved privately under temp upload dir');

    // Verify initial status history & Admin notifications
    $histRow = $testPdo->query("SELECT * FROM complaint_status_history WHERE complaint_id = {$repComplaintId}")->fetch();
    m8Assert($histRow !== false && $histRow['old_status'] === null && $histRow['new_status'] === 'UNDER_REVIEW', 'Initial status history NULL -> UNDER_REVIEW recorded');
    $adminNotifCount = (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$repComplaintId} AND user_id IN ({$adminId}, {$admin2Id})")->fetchColumn();
    m8AssertSame(2, $adminNotifCount, 'Both active Admins notified upon new complaint submission');

    // 3. Reject invalid category, invalid photo, oversized photo, and mass assignment
    $badCatRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 999,
        'title' => 'Bad Category',
        'description' => 'Description text',
        'location' => 'Building B',
    ], $rep1Header));
    m8AssertSame(422, $badCatRes->getStatusCode(), 'Non-existent category_id returns 422');

    $fakeImgRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Fake Image',
        'description' => 'Description text',
        'location' => 'Building B',
    ], $rep1Header, [
        'photo' => [
            'name' => 'shell.png',
            'type' => 'image/png',
            'tmp_name' => $fakeImage,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($fakeImage),
        ],
    ]));
    m8AssertSame(422, $fakeImgRes->getStatusCode(), 'Spoofed non-image file fails actual content validation (422)');

    $hugeImgRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Huge Image',
        'description' => 'Description text',
        'location' => 'Building B',
    ], $rep1Header, [
        'photo' => [
            'name' => 'huge.png',
            'type' => 'image/png',
            'tmp_name' => $oversizeImage,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($oversizeImage),
        ],
    ]));
    m8AssertSame(422, $hugeImgRes->getStatusCode(), 'Image exceeding 5 MB is rejected with 422');

    $massAssignRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Mass Assign Complaint',
        'description' => 'Description text',
        'location' => 'Building B',
        'reporter_id' => $rep2Id,
        'status' => 'COMPLETED',
    ], $rep1Header));
    m8AssertSame(422, $massAssignRes->getStatusCode(), 'Mass-assigning reporter_id/status returns 422');

    // Photo cleanup on DB failure after upload
    $filesBeforeFail = glob($tempUploadDir . DIRECTORY_SEPARATOR . 'complaints' . DIRECTORY_SEPARATOR . '*') ?: [];
    $testPdo->exec(
        "CREATE TRIGGER trg_fail_complaint_insert_m8
         BEFORE INSERT ON complaints
         FOR EACH ROW
         BEGIN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated DB insert failure';
         END"
    );
    $failInsertRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 1,
        'title' => 'Rollback Photo Cleanup',
        'description' => 'Should clean up uploaded photo when DB insert fails',
        'location' => 'Room 301',
    ], $rep1Header, [
        'photo' => [
            'name' => 'lamp.png',
            'type' => 'image/png',
            'tmp_name' => $validPng,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($validPng),
        ],
    ]));
    $testPdo->exec('DROP TRIGGER IF EXISTS trg_fail_complaint_insert_m8');
    $filesAfterFail = glob($tempUploadDir . DIRECTORY_SEPARATOR . 'complaints' . DIRECTORY_SEPARATOR . '*') ?: [];
    m8AssertSame(500, $failInsertRes->getStatusCode(), 'Simulated DB failure returns 500');
    m8AssertSame(count($filesBeforeFail), count($filesAfterFail), 'Orphan uploaded photo is cleaned up when DB insert fails');

    // 4. Reporter 2 submits a second complaint without photo; Reporter isolation checked
    $rep2CreateRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 6,
        'title' => 'WiFi router offline',
        'description' => 'No internet access in Library 3F.',
        'location' => 'Central Library 3F',
    ], $rep2Header));
    $rep2ComplaintId = (int) ($rep2CreateRes->getPayload()['data']['complaint']['id'] ?? 0);
    m8AssertSame(201, $rep2CreateRes->getStatusCode(), 'Reporter 2 creates complaint without photo (201)');

    $rep1ListRes = $app->handle(Request::create('GET', '/api/v1/complaints', [], [], $rep1Header));
    m8AssertSame(1, count($rep1ListRes->getPayload()['data'] ?? []), 'Reporter 1 lists only their own complaint');
    m8AssertSame(403, $app->handle(Request::create('GET', '/api/v1/complaints/' . $rep2ComplaintId, [], [], $rep1Header))->getStatusCode(), 'Reporter 1 cannot view Reporter 2 complaint (403)');
    m8AssertSame(403, $app->handle(Request::create('PATCH', '/api/v1/complaints/' . $repComplaintId, [], ['title' => 'Self edit'], $rep1Header))->getStatusCode(), 'Reporter cannot edit own submitted complaint (403)');
    m8AssertSame(403, $app->handle(Request::create('DELETE', '/api/v1/complaints/' . $repComplaintId, [], [], $rep1Header))->getStatusCode(), 'Reporter cannot delete own submitted complaint (403)');

    // 5. Admin creates Admin-originated complaint (reporter_id = NULL) & tests combined AND filters
    $admCreateRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'category_id' => 2,
        'title' => 'Water leak in Engineering corridor',
        'description' => 'Main pipe dripping near staircase.',
        'location' => 'Engineering Building 1F',
    ], $adminHeader));
    $admComplaint = $admCreateRes->getPayload()['data']['complaint'] ?? [];
    $admComplaintId = (int) ($admComplaint['id'] ?? 0);
    m8AssertSame(201, $admCreateRes->getStatusCode(), 'Admin creates Admin-originated complaint (201)');
    m8Assert(
        array_key_exists('reporter_id', $admComplaint) && $admComplaint['reporter_id'] === null,
        'Admin complaint sets reporter_id=NULL'
    );
    m8AssertSame($adminId, $admComplaint['created_by_admin_id'] ?? null, 'Admin complaint sets created_by_admin_id');

    // Admin list & combined AND filter (keyword=Engineering AND status=UNDER_REVIEW AND category_id=2)
    $admListAll = $app->handle(Request::create('GET', '/api/v1/complaints', [], [], $adminHeader));
    m8AssertSame(3, count($admListAll->getPayload()['data'] ?? []), 'Admin views all 3 complaints');

    $combinedFilter = $app->handle(Request::create('GET', '/api/v1/complaints?search=Engineering&status=UNDER_REVIEW&category_id=2', [], [], $adminHeader));
    $filteredItems = $combinedFilter->getPayload()['data'] ?? [];
    m8AssertSame(1, count($filteredItems), 'Combined AND filter narrows Engineering + UNDER_REVIEW + category 2 to 1 row');
    m8AssertSame($admComplaintId, $filteredItems[0]['id'] ?? null, 'Combined AND filter returns exact matching Admin complaint');

    // Admin edits complaint category & title without adding status history row
    $histCountBeforeEdit = (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$repComplaintId}")->fetchColumn();
    $admUpdateRes = $app->handle(Request::create('PATCH', '/api/v1/complaints/' . $repComplaintId, [], [
        'title' => 'Broken corridor LED lamp',
        'category_id' => 3,
    ], $adminHeader));
    m8AssertSame(200, $admUpdateRes->getStatusCode(), 'Admin updates complaint fields (200)');
    m8AssertSame(3, $admUpdateRes->getPayload()['data']['complaint']['category_id'] ?? null, 'Admin changed complaint category_id');
    $histCountAfterEdit = (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$repComplaintId}")->fetchColumn();
    m8AssertSame($histCountBeforeEdit, $histCountAfterEdit, 'Ordinary Admin edit without status change adds no status history row');

    // 6. Admin hard-delete cascades dependent records and deletes uploaded image file
    $deleteRes = $app->handle(Request::create('DELETE', '/api/v1/complaints/' . $repComplaintId, [], [], $adminHeader));
    m8AssertSame(200, $deleteRes->getStatusCode(), 'Admin hard-deletes complaint (200)');
    m8AssertSame(0, (int) $testPdo->query("SELECT COUNT(*) FROM complaints WHERE id = {$repComplaintId}")->fetchColumn(), 'Deleted complaint removed from complaints table');
    m8AssertSame(0, (int) $testPdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$repComplaintId}")->fetchColumn(), 'Cascaded status history deleted');
    m8AssertSame(0, (int) $testPdo->query("SELECT COUNT(*) FROM notifications WHERE complaint_id = {$repComplaintId}")->fetchColumn(), 'Cascaded notifications deleted');
    m8Assert(!is_file($tempUploadDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedRelPath)), 'Uploaded complaint image removed from disk on hard delete');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    cleanupDirectory($tempUploadDir);
    cleanupDirectory($tempFixturesDir);
}

echo sprintf("\nMilestone 8 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
