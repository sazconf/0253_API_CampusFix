<?php

declare(strict_types=1);

use App\Application;
use App\Database\AdminSeeder;
use App\Database\CategorySeeder;
use App\Database\MigrationRunner;
use App\Services\JwtService;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\ErrorHandler;
use App\Utils\ImageStorage;
use App\Utils\Request;
use App\Utils\Response;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function m13SecAssert(bool $condition, string $label): void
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

function m13SecAssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m13SecAssert(true, $label);
    } else {
        m13SecAssert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

// 1. ErrorHandler file/line concealment even in debug mode
$ex = new RuntimeException('Simulated internal error');
$debugRes = ErrorHandler::handleException($ex, true);
$debugErrors = $debugRes->getPayload()['errors'] ?? [];
m13SecAssertSame(500, $debugRes->getStatusCode(), 'ErrorHandler debug returns 500');
m13SecAssertSame('RuntimeException', $debugErrors['exception'] ?? null, 'ErrorHandler debug keeps exception class');
m13SecAssertSame('Simulated internal error', $debugErrors['detail'] ?? null, 'ErrorHandler debug keeps exception detail');
m13SecAssert(!array_key_exists('file', $debugErrors) && !array_key_exists('line', $debugErrors), 'ErrorHandler debug omits server filesystem path and line number');

$prodRes = ErrorHandler::handleException(new PDOException('SQLSTATE[HY000] select * from secret'), false);
m13SecAssertSame([], $prodRes->getPayload()['errors'] ?? null, 'ErrorHandler non-debug hides all exception details');

// 2. Security headers on JSON success, JSON error, and binary responses
$okRes = Response::success(['ping' => true]);
$errRes = Response::error('Bad request', 400);
$binRes = Response::binary('fake-bytes', 'image/png', 'sample.png');
m13SecAssertSame('nosniff', $okRes->getHeaders()['X-Content-Type-Options'] ?? null, 'JSON success sets X-Content-Type-Options: nosniff');
m13SecAssertSame('DENY', $okRes->getHeaders()['X-Frame-Options'] ?? null, 'JSON success sets X-Frame-Options: DENY');
m13SecAssertSame('nosniff', $errRes->getHeaders()['X-Content-Type-Options'] ?? null, 'JSON error sets X-Content-Type-Options: nosniff');
m13SecAssertSame('DENY', $errRes->getHeaders()['X-Frame-Options'] ?? null, 'JSON error sets X-Frame-Options: DENY');
m13SecAssertSame('nosniff', $binRes->getHeaders()['X-Content-Type-Options'] ?? null, 'Binary response sets X-Content-Type-Options: nosniff');
m13SecAssertSame('DENY', $binRes->getHeaders()['X-Frame-Options'] ?? null, 'Binary response sets X-Frame-Options: DENY');
m13SecAssertSame('private, no-store, max-age=0', $binRes->getHeaders()['Cache-Control'] ?? null, 'Binary response disables caching');

// 3. JWT secret minimum length enforcement per HMAC algorithm
$hs256ShortCaught = false;
try {
    new JwtService(str_repeat('a', 31), 'HS256');
} catch (RuntimeException) {
    $hs256ShortCaught = true;
}
m13SecAssert($hs256ShortCaught, 'JwtService rejects 31-byte secret for HS256');
$hs256Ok = new JwtService(str_repeat('a', 32), 'HS256');
m13SecAssertSame(900, JwtService::DEFAULT_ACCESS_TTL_SECONDS, 'JwtService enforces 900s (15-min) default TTL');
unset($hs256Ok);

$hs384ShortCaught = false;
try {
    new JwtService(str_repeat('b', 47), 'HS384');
} catch (RuntimeException) {
    $hs384ShortCaught = true;
}
m13SecAssert($hs384ShortCaught, 'JwtService rejects 47-byte secret for HS384');
new JwtService(str_repeat('b', 48), 'HS384');
m13SecAssert(true, 'JwtService accepts 48-byte secret for HS384');

$hs512ShortCaught = false;
try {
    new JwtService(str_repeat('c', 63), 'HS512');
} catch (RuntimeException) {
    $hs512ShortCaught = true;
}
m13SecAssert($hs512ShortCaught, 'JwtService rejects 63-byte secret for HS512');
new JwtService(str_repeat('c', 64), 'HS512');
m13SecAssert(true, 'JwtService accepts 64-byte secret for HS512');

// 4. public/.htaccess Apache hardening rules
$htaccess = file_get_contents($basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . '.htaccess');
m13SecAssert(is_string($htaccess) && str_contains($htaccess, 'Options -Indexes'), 'public/.htaccess disables directory indexing');
m13SecAssert(is_string($htaccess) && str_contains($htaccess, 'HTTP_AUTHORIZATION'), 'public/.htaccess preserves Authorization header');
m13SecAssert(is_string($htaccess) && str_contains($htaccess, 'RewriteRule (^|/)\. - [F,L]'), 'public/.htaccess blocks dotfiles and hidden directories');

// 5. Database-backed security & FR-022 technician keyword search verification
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

$testDbName = 'campusfix_test_m13_sec';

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

    // Reporter registration ignores/rejects client-supplied privileged fields
    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter A',
        'email' => 'repa@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));
    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Reporter B',
        'email' => 'repb@umy.ac.id',
        'password' => 'RepPass#2026',
        'password_confirmation' => 'RepPass#2026',
    ]));

    $repALogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'repa@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data'];
    $repAId = (int) $repALogin['user']['id'];
    $repAHeader = ['Authorization' => 'Bearer ' . $repALogin['access_token']];

    $repBLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'repb@umy.ac.id',
        'password' => 'RepPass#2026',
    ]))->getPayload()['data'];
    $repBId = (int) $repBLogin['user']['id'];
    $repBHeader = ['Authorization' => 'Bearer ' . $repBLogin['access_token']];

    $techCreate = $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tech M13',
        'email' => 'techm13@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader));
    $techId = (int) ($techCreate->getPayload()['data']['user']['id'] ?? 0);
    $techJwt = (string) $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'techm13@umy.ac.id',
        'password' => 'TechPass#2026',
    ]))->getPayload()['data']['access_token'];
    $techHeader = ['Authorization' => 'Bearer ' . $techJwt];

    // Mass assignment protection: reporter_id cannot be forged by Reporter A
    $forgedAttempt = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'title' => 'Leak in 100% Lab Pipe',
        'description' => 'Water dripping near circuit box.',
        'location' => 'Building F2 Room 101',
        'category_id' => 2,
        'reporter_id' => $repBId,
        'status' => 'CLOSED',
    ], $repAHeader));
    m13SecAssertSame(422, $forgedAttempt->getStatusCode(), 'Mass assignment of reporter_id/status on complaint creation is rejected with 422');

    // Fake image magic bytes rejected cleanly without saving files
    $storageBefore = count(glob($basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'complaints' . DIRECTORY_SEPARATOR . '*.{jpg,png,webp}', GLOB_BRACE) ?: []);
    $fakePngPath = tempnam(sys_get_temp_dir(), 'fakeimg_');
    file_put_contents($fakePngPath, '<?php echo "not an image"; ?>');
    $fakeUploadRes = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'title' => 'Fake Image Complaint',
        'description' => 'Attempting PHP file masquerading as PNG.',
        'location' => 'Building A',
        'category_id' => 1,
    ], $repAHeader, ['photo' => [
        'name' => 'shell.png',
        'type' => 'image/png',
        'tmp_name' => $fakePngPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($fakePngPath),
    ]]));
    @unlink($fakePngPath);
    $storageAfter = count(glob($basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'complaints' . DIRECTORY_SEPARATOR . '*.{jpg,png,webp}', GLOB_BRACE) ?: []);
    m13SecAssertSame(422, $fakeUploadRes->getStatusCode(), 'Executable masquerading as image is rejected with 422');
    m13SecAssertSame($storageBefore, $storageAfter, 'Rejected upload leaves zero orphan files in private storage');

    // Create two complaints and assign both to Tech M13 to test FR-022 keyword search & wildcard escaping
    $c1Res = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'title' => '100% Flood in Lab',
        'description' => 'Pipe leak above electrical rack.',
        'location' => 'Gedung E1',
        'category_id' => 2,
    ], $repAHeader));
    $c1Id = (int) ($c1Res->getPayload()['data']['complaint']['id'] ?? 0);

    $c2Res = $app->handle(Request::create('POST', '/api/v1/complaints', [], [
        'title' => 'Broken Ceiling Light',
        'description' => 'Flickering ballast on 2nd floor.',
        'location' => 'Gedung F4',
        'category_id' => 1,
    ], $repAHeader));
    $c2Id = (int) ($c2Res->getPayload()['data']['complaint']['id'] ?? 0);

    $app->handle(Request::create('POST', "/api/v1/complaints/{$c1Id}/assign", [], ['technician_id' => $techId], $adminHeader));
    $app->handle(Request::create('POST', "/api/v1/complaints/{$c2Id}/assign", [], ['technician_id' => $techId], $adminHeader));

    // FR-022 keyword search via `search` and `keyword`
    $techAll = $app->handle(Request::create('GET', '/api/v1/technician/tasks', [], [], $techHeader));
    m13SecAssertSame(2, count($techAll->getPayload()['data']), 'Technician sees both assigned active tasks unfiltered');

    $techByTitle = $app->handle(Request::create('GET', '/api/v1/technician/tasks', ['search' => 'Ceiling'], [], $techHeader));
    m13SecAssertSame(1, count($techByTitle->getPayload()['data']), 'FR-022 Technician tasks search filters by title');
    m13SecAssertSame($c2Id, (int) $techByTitle->getPayload()['data'][0]['id'], 'FR-022 Technician tasks search returns matching task ID');

    $techByLocation = $app->handle(Request::create('GET', '/api/v1/technician/tasks', ['keyword' => 'Gedung E1'], [], $techHeader));
    m13SecAssertSame(1, count($techByLocation->getPayload()['data']), 'FR-022 Technician tasks keyword param filters by location');

    // Wildcard safety: '%' must match literal '100%' complaint only, not Broken Ceiling Light
    $techWildcard = $app->handle(Request::create('GET', '/api/v1/technician/tasks', ['search' => '%'], [], $techHeader));
    m13SecAssertSame(1, count($techWildcard->getPayload()['data']), 'LIKE wildcard % is escaped in technician task search (no wildcard match-all)');
    m13SecAssertSame($c1Id, (int) $techWildcard->getPayload()['data'][0]['id'], 'Escaped % matches only literal % in title');

    // Cross-user notification concealment check (404, not leaking existence)
    $adminNotifs = $app->handle(Request::create('GET', '/api/v1/notifications', [], [], $adminHeader))->getPayload()['data'];
    $adminNotifId = (int) $adminNotifs[0]['id'];
    $crossRead = $app->handle(Request::create('PATCH', "/api/v1/notifications/{$adminNotifId}/read", [], [], $repBHeader));
    m13SecAssertSame(404, $crossRead->getStatusCode(), 'Cross-account notification mark-read returns 404 without resource leakage');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
}

echo "\nMilestone 13 Security Audit Summary: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
