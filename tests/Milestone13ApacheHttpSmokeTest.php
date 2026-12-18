<?php

declare(strict_types=1);

use App\Database\AdminSeeder;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "The PHP cURL extension is required for Apache HTTP smoke testing.\n");
    exit(1);
}

$basePath = dirname(__DIR__);
Env::load($basePath, true);
Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

$passed = 0;
$failed = 0;

function m13HttpAssert(bool $condition, string $label): void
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

function m13HttpAssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m13HttpAssert(true, $label);
    } else {
        m13HttpAssert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

/**
 * Send a real HTTP request through XAMPP Apache via libcurl.
 * Resolves campusfix-api.local -> 127.0.0.1:80 so VirtualHost routing works even without editing C:\Windows\System32\drivers\etc\hosts.
 *
 * @param array<int, string> $headers
 * @return array{status: int, headers: array<string, string>, raw_body: string, json: ?array<string, mixed>}
 */
function httpRequest(
    string $method,
    string $url,
    array $headers = [],
    mixed $body = null,
    bool $isMultipart = false
): array {
    $ch = curl_init();
    if ($ch === false) {
        throw new RuntimeException('Failed to initialize cURL.');
    }

    $respHeaders = [];
    $curlHeaders = $headers;
    if ($body !== null && !$isMultipart && is_array($body)) {
        $body = json_encode($body, JSON_THROW_ON_ERROR);
        $curlHeaders[] = 'Content-Type: application/json';
    }

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_RESOLVE => ['campusfix-api.local:80:127.0.0.1'],
        CURLOPT_HTTPHEADER => $curlHeaders,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        },
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $rawBody = curl_exec($ch);
    if ($rawBody === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Apache HTTP request failed for {$method} {$url}: {$err}");
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode($rawBody, true);
    return [
        'status' => $status,
        'headers' => $respHeaders,
        'raw_body' => $rawBody,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

// Generate a valid minimal 1x1 PNG in temp directory for multipart file upload tests
function createTempPng(): string
{
    $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    $path = tempnam(sys_get_temp_dir(), 'm13png_');
    if ($path === false) {
        throw new RuntimeException('Unable to create temp PNG file.');
    }
    $pngPath = $path . '.png';
    @unlink($path);
    file_put_contents($pngPath, base64_decode($pngBase64, true));
    return $pngPath;
}

$baseUrl = rtrim((string) ($_ENV['CAMPUSFIX_TEST_BASE_URL'] ?? 'http://campusfix-api.local/api/v1'), '/');
$rootUrl = preg_replace('#/api/v1$#', '', $baseUrl) ?: 'http://campusfix-api.local';
$runTag = bin2hex(random_bytes(4));
$pdo = Database::getConnection();

$adminEmail = "m13.admin.{$runTag}@campusfix.local";
$adminPass = 'M13Admin#' . $runTag;
$repEmail = "m13.rep.{$runTag}@umy.ac.id";
$repPass = 'M13Rep#' . $runTag;
$rep2Email = "m13.rep2.{$runTag}@umy.ac.id";
$rep2Pass = 'M13Rep2#' . $runTag;
$tech1Email = "m13.tech1.{$runTag}@umy.ac.id";
$tech1Pass = 'M13Tech1#' . $runTag;
$tech2Email = "m13.tech2.{$runTag}@umy.ac.id";
$tech2Pass = 'M13Tech2#' . $runTag;

$createdComplaintIds = [];
$createdUserEmails = [$adminEmail, $repEmail, $rep2Email, $tech1Email, $tech2Email];
$tempFiles = [];

try {
    // Provision isolated disposable Admin directly in DB (outside public/app UI per SRS)
    (new AdminSeeder($pdo))->seed('M13 Smoke Admin', $adminEmail, $adminPass);

    // 1. Apache virtual host, health check, CORS, security headers, 404, 405, dotfile block
    $health = httpRequest('GET', "{$baseUrl}/health");
    m13HttpAssertSame(200, $health['status'], 'Apache HTTP GET /api/v1/health returns 200');
    m13HttpAssertSame('ok', $health['json']['data']['status'] ?? null, 'Apache health payload returns status=ok');
    m13HttpAssertSame('nosniff', $health['headers']['x-content-type-options'] ?? null, 'Apache returns X-Content-Type-Options: nosniff');
    m13HttpAssertSame('DENY', $health['headers']['x-frame-options'] ?? null, 'Apache returns X-Frame-Options: DENY');

    $options = httpRequest('OPTIONS', "{$baseUrl}/health", ['Origin: http://campusfix-api.local']);
    m13HttpAssertSame(204, $options['status'], 'Apache OPTIONS preflight returns 204');
    m13HttpAssert(isset($options['headers']['access-control-allow-methods']), 'Apache OPTIONS returns CORS allow-methods header');

    $notFound = httpRequest('GET', "{$baseUrl}/non-existent-endpoint-{$runTag}");
    m13HttpAssertSame(404, $notFound['status'], 'Apache unknown API path returns 404');

    $methodNotAllowed = httpRequest('POST', "{$baseUrl}/health");
    m13HttpAssertSame(405, $methodNotAllowed['status'], 'Apache unsupported method returns 405');

    $dotEnvCheck = httpRequest('GET', "{$rootUrl}/.htaccess");
    m13HttpAssert($dotEnvCheck['status'] === 403 || $dotEnvCheck['status'] === 404, 'Apache blocks hidden dotfiles in document root');

    // 2. Authentication: Register Reporter, Login all roles, Refresh rotation, Logout revocation
    $reg1 = httpRequest('POST', "{$baseUrl}/auth/register", [], [
        'name' => 'M13 Reporter One',
        'email' => $repEmail,
        'password' => $repPass,
        'password_confirmation' => $repPass,
    ]);
    m13HttpAssertSame(201, $reg1['status'], 'Apache POST /auth/register creates Reporter (201)');

    $reg2 = httpRequest('POST', "{$baseUrl}/auth/register", [], [
        'name' => 'M13 Reporter Two',
        'email' => $rep2Email,
        'password' => $rep2Pass,
        'password_confirmation' => $rep2Pass,
    ]);
    m13HttpAssertSame(201, $reg2['status'], 'Apache POST /auth/register creates second Reporter (201)');

    $adminLogin = httpRequest('POST', "{$baseUrl}/auth/login", [], ['email' => $adminEmail, 'password' => $adminPass]);
    m13HttpAssertSame(200, $adminLogin['status'], 'Apache Admin login succeeds');
    $adminJwt = (string) ($adminLogin['json']['data']['access_token'] ?? '');
    $adminRefresh = (string) ($adminLogin['json']['data']['refresh_token'] ?? '');
    $adminAuth = ["Authorization: Bearer {$adminJwt}"];

    $repLogin = httpRequest('POST', "{$baseUrl}/auth/login", [], ['email' => $repEmail, 'password' => $repPass]);
    m13HttpAssertSame(200, $repLogin['status'], 'Apache Reporter login succeeds');
    $repAuth = ['Authorization: Bearer ' . ($repLogin['json']['data']['access_token'] ?? '')];
    $repRefresh = (string) ($repLogin['json']['data']['refresh_token'] ?? '');

    $rep2Login = httpRequest('POST', "{$baseUrl}/auth/login", [], ['email' => $rep2Email, 'password' => $rep2Pass]);
    $rep2Auth = ['Authorization: Bearer ' . ($rep2Login['json']['data']['access_token'] ?? '')];

    // Refresh rotation over HTTP
    $rotated = httpRequest('POST', "{$baseUrl}/auth/refresh", [], ['refresh_token' => $adminRefresh]);
    m13HttpAssertSame(200, $rotated['status'], 'Apache POST /auth/refresh rotates token pair');
    $newAdminRefresh = (string) ($rotated['json']['data']['refresh_token'] ?? '');
    m13HttpAssert($newAdminRefresh !== '' && $newAdminRefresh !== $adminRefresh, 'Rotated refresh token differs from old token');

    $reused = httpRequest('POST', "{$baseUrl}/auth/refresh", [], ['refresh_token' => $adminRefresh]);
    m13HttpAssertSame(401, $reused['status'], 'Reusing old refresh token fails with 401 over HTTP');

    // 3. User Management (create two Technicians, list, patch, RBAC)
    $repUsersBlocked = httpRequest('GET', "{$baseUrl}/users", $repAuth);
    m13HttpAssertSame(403, $repUsersBlocked['status'], 'Reporter blocked from GET /users (403)');

    $tech1Res = httpRequest('POST', "{$baseUrl}/users", $adminAuth, [
        'name' => 'M13 Tech One',
        'email' => $tech1Email,
        'password' => $tech1Pass,
        'role' => 'TECHNICIAN',
    ]);
    m13HttpAssertSame(201, $tech1Res['status'], 'Admin creates Technician 1 via POST /users');
    $tech1Id = (int) ($tech1Res['json']['data']['user']['id'] ?? 0);

    $tech2Res = httpRequest('POST', "{$baseUrl}/users", $adminAuth, [
        'name' => 'M13 Tech Two',
        'email' => $tech2Email,
        'password' => $tech2Pass,
        'role' => 'TECHNICIAN',
    ]);
    m13HttpAssertSame(201, $tech2Res['status'], 'Admin creates Technician 2 via POST /users');
    $tech2Id = (int) ($tech2Res['json']['data']['user']['id'] ?? 0);

    $tech1Login = httpRequest('POST', "{$baseUrl}/auth/login", [], ['email' => $tech1Email, 'password' => $tech1Pass]);
    $tech1Auth = ['Authorization: Bearer ' . ($tech1Login['json']['data']['access_token'] ?? '')];
    $tech2Login = httpRequest('POST', "{$baseUrl}/auth/login", [], ['email' => $tech2Email, 'password' => $tech2Pass]);
    $tech2Auth = ['Authorization: Bearer ' . ($tech2Login['json']['data']['access_token'] ?? '')];

    // 4. Categories over Apache
    $unauthCat = httpRequest('GET', "{$baseUrl}/categories");
    m13HttpAssertSame(401, $unauthCat['status'], 'Unauthenticated GET /categories returns 401');

    $catRes = httpRequest('GET', "{$baseUrl}/categories", $repAuth);
    m13HttpAssertSame(200, $catRes['status'], 'Authenticated GET /categories returns 200');
    m13HttpAssertSame(6, count($catRes['json']['data'] ?? []), 'Apache GET /categories returns 6 seeded categories');

    // 5. Multipart Complaint upload + Admin null-reporter complaint + Combined AND filter + Edit + Cross-reporter 403
    $complaintPng = createTempPng();
    $tempFiles[] = $complaintPng;
    $createMultipart = httpRequest('POST', "{$baseUrl}/complaints", $repAuth, [
        'title' => "Broken AC {$runTag}",
        'description' => 'AC compressor leaking water onto desk.',
        'location' => 'Gedung G4 Room 202',
        'category_id' => '1',
        'photo' => new CURLFile($complaintPng, 'image/png', 'ac_leak.png'),
    ], true);
    m13HttpAssertSame(201, $createMultipart['status'], 'Apache multipart POST /complaints with PNG returns 201');
    $c1Id = (int) ($createMultipart['json']['data']['complaint']['id'] ?? 0);
    $createdComplaintIds[] = $c1Id;

    $adminComplaint = httpRequest('POST', "{$baseUrl}/complaints", $adminAuth, [
        'title' => "Admin Hallway Gate {$runTag}",
        'description' => 'Gate hinge damaged near north parking.',
        'location' => 'North Gate',
        'category_id' => 3,
    ]);
    m13HttpAssertSame(201, $adminComplaint['status'], 'Apache Admin POST /complaints without reporter returns 201');
    $c2Id = (int) ($adminComplaint['json']['data']['complaint']['id'] ?? 0);
    $createdComplaintIds[] = $c2Id;

    // Cross-reporter concealment/denial
    $rep2Denied = httpRequest('GET', "{$baseUrl}/complaints/{$c1Id}", $rep2Auth);
    m13HttpAssert($rep2Denied['status'] === 403 || $rep2Denied['status'] === 404, 'Reporter Two denied access to Reporter One complaint over Apache');

    // Combined AND filters
    $filtered = httpRequest('GET', "{$baseUrl}/complaints?status=UNDER_REVIEW&category_id=1&search={$runTag}", $repAuth);
    m13HttpAssertSame(200, $filtered['status'], 'Apache combined AND filter on GET /complaints returns 200');
    m13HttpAssertSame(1, count($filtered['json']['data'] ?? []), 'Combined AND filter narrows to matching complaint');

    // Admin edit
    $edited = httpRequest('PATCH', "{$baseUrl}/complaints/{$c2Id}", $adminAuth, ['location' => 'North Gate Main']);
    m13HttpAssertSame(200, $edited['status'], 'Apache Admin PATCH /complaints/{id} succeeds');

    // 6. Assignment + Reassignment + Tech Tasks keyword search
    $assign1 = httpRequest('POST', "{$baseUrl}/complaints/{$c1Id}/assign", $adminAuth, ['technician_id' => $tech1Id]);
    m13HttpAssertSame(200, $assign1['status'], 'Apache Admin assigns Technician 1 (200)');

    $reassign = httpRequest('POST', "{$baseUrl}/complaints/{$c1Id}/assign", $adminAuth, ['technician_id' => $tech2Id]);
    m13HttpAssertSame(200, $reassign['status'], 'Apache Admin reassigns to Technician 2 (200)');

    $tech1LostAccess = httpRequest('GET', "{$baseUrl}/complaints/{$c1Id}", $tech1Auth);
    m13HttpAssertSame(403, $tech1LostAccess['status'], 'Unassigned Technician 1 loses access (403)');

    $tech2Tasks = httpRequest('GET', "{$baseUrl}/technician/tasks?search={$runTag}", $tech2Auth);
    m13HttpAssertSame(200, $tech2Tasks['status'], 'Apache GET /technician/tasks?search=... returns 200');
    m13HttpAssertSame(1, count($tech2Tasks['json']['data'] ?? []), 'Assigned Technician 2 finds reassigned complaint via search');

    // 7. Multipart Completion Report -> Rework -> Resubmit -> COMPLETED -> CLOSED -> History -> Photo Streaming
    $reportPng1 = createTempPng();
    $tempFiles[] = $reportPng1;
    $repReport1 = httpRequest('POST', "{$baseUrl}/complaints/{$c1Id}/completion-report", $tech2Auth, [
        'remark' => 'Cleaned AC drain pipe.',
        'photo' => new CURLFile($reportPng1, 'image/png', 'done1.png'),
    ], true);
    m13HttpAssertSame(201, $repReport1['status'], 'Apache multipart completion-report #1 returns 201');
    $r1Id = (int) ($repReport1['json']['data']['completion_report']['id'] ?? 0);

    $reworkRes = httpRequest('POST', "{$baseUrl}/complaints/{$c1Id}/rework", $adminAuth, [
        'remark' => 'Please verify water pressure test.',
    ]);
    m13HttpAssertSame(200, $reworkRes['status'], 'Apache Admin rework request returns 200');

    $reportPng2 = createTempPng();
    $tempFiles[] = $reportPng2;
    $repReport2 = httpRequest('POST', "{$baseUrl}/complaints/{$c1Id}/completion-report", $tech2Auth, [
        'remark' => 'Pressure test passed; zero leaks.',
        'photo' => new CURLFile($reportPng2, 'image/png', 'done2.png'),
    ], true);
    m13HttpAssertSame(201, $repReport2['status'], 'Apache multipart completion-report #2 after rework returns 201');

    $completeRes = httpRequest('PATCH', "{$baseUrl}/complaints/{$c1Id}/status", $adminAuth, [
        'status' => 'COMPLETED',
        'remark' => 'Verified fixed.',
    ]);
    m13HttpAssertSame(200, $completeRes['status'], 'Apache Admin marks complaint COMPLETED (200)');

    $closeRes = httpRequest('PATCH', "{$baseUrl}/complaints/{$c2Id}/status", $adminAuth, [
        'status' => 'CLOSED',
        'remark' => 'Duplicate entry closed.',
    ]);
    m13HttpAssertSame(200, $closeRes['status'], 'Apache Admin marks Admin complaint CLOSED (200)');

    $historyRes = httpRequest('GET', "{$baseUrl}/complaints/{$c1Id}/history", $repAuth);
    m13HttpAssertSame(200, $historyRes['status'], 'Apache GET /complaints/{id}/history returns 200');
    m13HttpAssertSame(3, count($historyRes['json']['data'] ?? []), 'History contains UNDER_REVIEW -> ASSIGNED_IN_PROGRESS -> COMPLETED');

    // Authenticated binary image streaming
    $cPhoto = httpRequest('GET', "{$baseUrl}/complaints/{$c1Id}/photo", $repAuth);
    m13HttpAssertSame(200, $cPhoto['status'], 'Apache GET /complaints/{id}/photo streams 200');
    m13HttpAssertSame('image/png', $cPhoto['headers']['content-type'] ?? null, 'Complaint photo streams image/png Content-Type');
    m13HttpAssert(str_starts_with($cPhoto['raw_body'], "\x89PNG"), 'Complaint photo returns valid PNG binary bytes');

    $rPhoto = httpRequest('GET', "{$baseUrl}/completion-reports/{$r1Id}/photo", $adminAuth);
    m13HttpAssertSame(200, $rPhoto['status'], 'Apache GET /completion-reports/{id}/photo streams 200');
    m13HttpAssert(str_starts_with($rPhoto['raw_body'], "\x89PNG"), 'Completion report photo returns valid PNG binary bytes');

    $rPhotoDenied = httpRequest('GET', "{$baseUrl}/completion-reports/{$r1Id}/photo", $rep2Auth);
    m13HttpAssertSame(403, $rPhotoDenied['status'], 'Unauthorized Reporter Two gets 403 on completion report photo');

    // 8. Notifications + Dashboards
    $repNotifs = httpRequest('GET', "{$baseUrl}/notifications", $repAuth);
    m13HttpAssertSame(200, $repNotifs['status'], 'Apache GET /notifications returns 200');
    $firstNotifId = (int) ($repNotifs['json']['data'][0]['id'] ?? 0);
    m13HttpAssert($firstNotifId > 0, 'Reporter received status change notification');

    $markRead = httpRequest('PATCH', "{$baseUrl}/notifications/{$firstNotifId}/read", $repAuth);
    m13HttpAssertSame(200, $markRead['status'], 'Apache PATCH /notifications/{id}/read succeeds');

    $adminDash = httpRequest('GET', "{$baseUrl}/dashboard", $adminAuth);
    m13HttpAssertSame(200, $adminDash['status'], 'Apache Admin GET /dashboard returns 200');

    $repDash = httpRequest('GET', "{$baseUrl}/dashboard", $repAuth);
    m13HttpAssertSame(200, $repDash['status'], 'Apache Reporter GET /dashboard returns 200');

    $techDash = httpRequest('GET', "{$baseUrl}/dashboard", $tech2Auth);
    m13HttpAssertSame(200, $techDash['status'], 'Apache Technician GET /dashboard returns 200');

    // 9. Hard delete both complaints via API so DB cascade + photo cleanup also get verified via Apache
    foreach ($createdComplaintIds as $idx => $cid) {
        $del = httpRequest('DELETE', "{$baseUrl}/complaints/{$cid}", $adminAuth);
        m13HttpAssertSame(200, $del['status'], "Apache DELETE /complaints/{$cid} cleans complaint and stored photos");
        unset($createdComplaintIds[$idx]);
    }

    // 10. Logout revocation over HTTP
    $logout = httpRequest('POST', "{$baseUrl}/auth/logout", $repAuth, ['refresh_token' => $repRefresh]);
    m13HttpAssertSame(200, $logout['status'], 'Apache POST /auth/logout revokes Reporter refresh token');

    $refreshAfterLogout = httpRequest('POST', "{$baseUrl}/auth/refresh", [], ['refresh_token' => $repRefresh]);
    m13HttpAssertSame(401, $refreshAfterLogout['status'], 'Revoked refresh token fails after Apache logout');
} finally {
    foreach ($tempFiles as $tmp) {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }

    // Best-effort cleanup of any leftover test complaints/users in campusfix_db so zero test artifacts remain
    try {
        foreach ($createdComplaintIds as $cid) {
            if ($cid > 0) {
                $stmt = $pdo->prepare('DELETE FROM complaints WHERE id = :id');
                $stmt->execute(['id' => $cid]);
            }
        }
        $placeholders = implode(',', array_fill(0, count($createdUserEmails), '?'));
        $delUsers = $pdo->prepare("DELETE FROM users WHERE email IN ({$placeholders})");
        $delUsers->execute($createdUserEmails);
    } catch (Throwable) {
    }
}

echo "\nMilestone 13 Apache HTTP Smoke Summary: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
