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

function m7Assert(bool $condition, string $label): void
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

function m7AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m7Assert(true, $label);
    } else {
        m7Assert(false, sprintf(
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

$testDbName = 'campusfix_test_m7';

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

    // Seed users for all 3 roles
    $adminSeed = (new AdminSeeder($testPdo))->seed('System Admin', 'admin@campusfix.local', 'AdminPass#2026');
    $adminLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'admin@campusfix.local',
        'password' => 'AdminPass#2026',
    ]));
    $adminHeader = ['Authorization' => 'Bearer ' . (string) $adminLogin->getPayload()['data']['access_token']];

    $app->handle(Request::create('POST', '/api/v1/auth/register', [], [
        'name' => 'Rina Reporter',
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
        'password_confirmation' => 'ReporterPass#2026',
    ]));
    $repLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'rina@umy.ac.id',
        'password' => 'ReporterPass#2026',
    ]));
    $repHeader = ['Authorization' => 'Bearer ' . (string) $repLogin->getPayload()['data']['access_token']];

    $app->handle(Request::create('POST', '/api/v1/users', [], [
        'name' => 'Tono Tech',
        'email' => 'tono@umy.ac.id',
        'password' => 'TechPass#2026',
        'role' => 'TECHNICIAN',
    ], $adminHeader));
    $techLogin = $app->handle(Request::create('POST', '/api/v1/auth/login', [], [
        'email' => 'tono@umy.ac.id',
        'password' => 'TechPass#2026',
    ]));
    $techHeader = ['Authorization' => 'Bearer ' . (string) $techLogin->getPayload()['data']['access_token']];

    // 1. Unauthenticated request returns 401
    $unauthRes = $app->handle(Request::create('GET', '/api/v1/categories'));
    m7AssertSame(401, $unauthRes->getStatusCode(), 'Unauthenticated GET /api/v1/categories returns 401');

    // 2. Empty category table handled cleanly before seeding
    $emptyRes = $app->handle(Request::create('GET', '/api/v1/categories', [], [], $repHeader));
    m7AssertSame(200, $emptyRes->getStatusCode(), 'Empty category table still returns 200 cleanly');
    m7AssertSame([], $emptyRes->getPayload()['data'] ?? null, 'Empty category table returns empty array');

    // 3. Seed 6 categories and verify all 3 authenticated roles
    (new CategorySeeder($testPdo))->seed();

    $expectedNames = [
        'Electrical Problems',
        'Plumbing & Water',
        'Furniture & Fixtures',
        'Building & Structural',
        'Cleaning & Sanitation',
        'IT & Network',
    ];

    foreach (['REPORTER' => $repHeader, 'ADMIN' => $adminHeader, 'TECHNICIAN' => $techHeader] as $role => $header) {
        $res = $app->handle(Request::create('GET', '/api/v1/categories', [], [], $header));
        $payload = $res->getPayload();
        $items = $payload['data'] ?? [];
        m7AssertSame(200, $res->getStatusCode(), "{$role} retrieves categories (200)");
        m7AssertSame(6, count($items), "{$role} receives exact 6 categories");
        m7AssertSame($expectedNames, array_column($items, 'name'), "{$role} receives categories in deterministic SRS order");
        m7Assert(
            isset($items[0]['id'], $items[0]['name'], $items[0]['description'])
            && is_int($items[0]['id'])
            && !isset($items[0]['created_at']),
            "{$role} category payload exposes exact id, name, description fields"
        );
    }

    // 4. Verify no category write endpoints exist (405 Method Not Allowed)
    foreach (['POST', 'PATCH', 'PUT', 'DELETE'] as $method) {
        $writeRes = $app->handle(Request::create($method, '/api/v1/categories', [], ['name' => 'Custom'], $adminHeader));
        m7AssertSame(405, $writeRes->getStatusCode(), "{$method} /api/v1/categories rejected with 405");
    }

    // Confirm registered routes contain no POST/PATCH/DELETE under /categories
    $categoryRoutes = array_filter(
        $app->router()->routes(),
        static fn (array $r): bool => str_contains($r['pattern'], '/categories')
    );
    m7AssertSame(1, count($categoryRoutes), 'Router has only 1 route under /categories (GET read-only)');
} finally {
    Database::disconnect();
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
}

echo sprintf("\nMilestone 7 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
