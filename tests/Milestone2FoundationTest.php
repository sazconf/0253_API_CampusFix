<?php

declare(strict_types=1);

use App\Application;
use App\Utils\Config;
use App\Utils\Env;
use App\Utils\ErrorHandler;
use App\Utils\HttpException;
use App\Utils\Logger;
use App\Utils\Request;
use App\Utils\Response;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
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

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo sprintf(
            "[FAIL] %s (expected: %s, actual: %s)\n",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        );
    }
}

// 1. Environment loading & Config dot-notation
Env::load($basePath, true);
Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

assertSameValue('http://campusfix-api.local', Config::get('app.url'), 'Config loads app.url');
assertSameValue('/api/v1', Config::get('app.api_prefix'), 'Config loads app.api_prefix');
assertSameValue('utf8mb4', Config::get('database.charset'), 'Config loads database.charset');
assertSameValue('fallback', Config::get('nonexistent.key', 'fallback'), 'Config returns default for missing key');

// 2. Env validation failure when a required variable is missing
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_env_test_' . uniqid();
mkdir($tmpDir, 0775, true);
file_put_contents(
    $tmpDir . DIRECTORY_SEPARATOR . '.env',
    "APP_NAME=Test\nAPP_ENV=local\nAPP_URL=http://campusfix-api.local\nAPI_PREFIX=/api/v1\n"
);

$savedEnv = $_ENV;
$savedServer = $_SERVER;
foreach ([
    'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME',
    'AUTH_TOKEN_SECRET', 'AUTH_TOKEN_TTL_SECONDS',
    'UPLOAD_MAX_SIZE_BYTES', 'UPLOAD_ALLOWED_MIME_TYPES', 'UPLOAD_BASE_PATH',
] as $key) {
    unset($_ENV[$key], $_SERVER[$key]);
    putenv($key);
}

$envValidationThrew = false;
try {
    Env::load($tmpDir, true);
} catch (RuntimeException $e) {
    $envValidationThrew = str_contains($e->getMessage(), 'AUTH_TOKEN_SECRET');
}
assertTrue($envValidationThrew, 'Env::load throws RuntimeException when required variables are missing');

$_ENV = $savedEnv;
$_SERVER = $savedServer;
@unlink($tmpDir . DIRECTORY_SEPARATOR . '.env');
@rmdir($tmpDir);
Env::load($basePath, true);

// 3. Request parsing & invalid JSON handling
$request = Request::createFromRaw(
    'POST',
    '/api/v1/complaints/?page=2',
    '{"title":"Broken AC"}',
    ['Content-Type' => 'application/json', 'Authorization' => 'Bearer test-token-123'],
    ['page' => '2']
);
assertSameValue('POST', $request->method(), 'Request normalizes HTTP method');
assertSameValue('/api/v1/complaints', $request->path(), 'Request strips query string and trailing slash');
assertSameValue('2', $request->query('page'), 'Request reads query parameter');
assertSameValue('Broken AC', $request->body('title'), 'Request decodes JSON body');
assertSameValue('test-token-123', $request->bearerToken(), 'Request extracts Bearer token');

$invalidJsonThrew = false;
try {
    Request::createFromRaw('POST', '/api/v1/complaints', '{invalid json', ['Content-Type' => 'application/json']);
} catch (HttpException $e) {
    $invalidJsonThrew = $e->getStatusCode() === 400;
}
assertTrue($invalidJsonThrew, 'Request throws 400 HttpException on malformed JSON');

// 4. Response JSON envelope
$successResponse = Response::success(['ping' => 'pong'], 'Healthy', 200);
$successPayload = $successResponse->getPayload();
assertSameValue(200, $successResponse->getStatusCode(), 'Response::success sets status code');
assertSameValue(true, $successPayload['success'], 'Response::success sets success=true');
assertSameValue('pong', $successPayload['data']['ping'], 'Response::success embeds data');
assertTrue(isset($successPayload['meta']['timestamp']), 'Response::success includes timestamp metadata');

$errorResponse = Response::error('Validation failed.', 422, ['title' => ['Required']]);
$errorPayload = $errorResponse->getPayload();
assertSameValue(422, $errorResponse->getStatusCode(), 'Response::error sets status code');
assertSameValue(false, $errorPayload['success'], 'Response::error sets success=false');
assertSameValue(['title' => ['Required']], $errorPayload['errors'], 'Response::error embeds errors');

// 5. Centralized ErrorHandler behavior
$testLogFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_test_' . uniqid() . '.log';
$testLogger = new Logger($testLogFile);

$httpHandled = ErrorHandler::handleException(HttpException::notFound('Item missing.'), false, $testLogger);
assertSameValue(404, $httpHandled->getStatusCode(), 'ErrorHandler preserves HttpException status code');
assertSameValue('Item missing.', $httpHandled->getPayload()['message'], 'ErrorHandler preserves HttpException message');

$prodHandled = ErrorHandler::handleException(new RuntimeException('Sensitive DB error'), false, $testLogger);
assertSameValue(500, $prodHandled->getStatusCode(), 'ErrorHandler maps generic Throwable to 500');
assertSameValue([], $prodHandled->getPayload()['errors'], 'ErrorHandler hides exception details when debug=false');

$debugHandled = ErrorHandler::handleException(new RuntimeException('Sensitive DB error'), true, $testLogger);
assertSameValue('Sensitive DB error', $debugHandled->getPayload()['errors']['detail'] ?? null, 'ErrorHandler exposes exception detail when debug=true');
assertTrue(is_file($testLogFile) && str_contains((string) file_get_contents($testLogFile), 'Sensitive DB error'), 'Logger writes error entry to log file');
@unlink($testLogFile);

// 6. End-to-end Application::handle dispatch
$app = new Application($basePath, true);

$healthRes = $app->handle(Request::create('GET', '/api/v1/health'));
$healthPayload = $healthRes->getPayload();
assertSameValue(200, $healthRes->getStatusCode(), 'GET /api/v1/health returns 200');
assertSameValue(true, $healthPayload['success'], 'Health endpoint returns success=true');
assertSameValue('ok', $healthPayload['data']['status'] ?? null, 'Health endpoint returns status=ok');
assertSameValue('v1', $healthPayload['data']['api_version'] ?? null, 'Health endpoint returns api_version=v1');
assertSameValue(PHP_VERSION, $healthPayload['data']['php_version'] ?? null, 'Health endpoint returns php_version');

$methodRes = $app->handle(Request::create('POST', '/api/v1/health'));
assertSameValue(405, $methodRes->getStatusCode(), 'POST /api/v1/health returns 405 Method Not Allowed');

$notFoundRes = $app->handle(Request::create('GET', '/api/v1/unknown-route'));
assertSameValue(404, $notFoundRes->getStatusCode(), 'Unknown route returns 404 Not Found');

$optionsRes = $app->handle(Request::create('OPTIONS', '/api/v1/health'));
assertSameValue(204, $optionsRes->getStatusCode(), 'OPTIONS preflight returns 204');
assertTrue(array_key_exists('Access-Control-Allow-Origin', $optionsRes->getHeaders()), 'OPTIONS response includes CORS header');

echo sprintf("\nSummary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
