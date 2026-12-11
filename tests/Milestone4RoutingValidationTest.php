<?php

declare(strict_types=1);

use App\Application;
use App\Middleware\CorsMiddleware;
use App\Middleware\MiddlewareInterface;
use App\Middleware\MiddlewarePipeline;
use App\Routing\Router;
use App\Utils\ErrorHandler;
use App\Utils\HttpException;
use App\Utils\Request;
use App\Utils\Response;
use App\Validators\AbstractValidator;
use App\Validators\Validator;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$passed = 0;
$failed = 0;

function m4Assert(bool $condition, string $label): void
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

function m4AssertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        m4Assert(true, $label);
    } else {
        m4Assert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

/**
 * Helper recorder middleware for verifying order, request forwarding, and short-circuiting.
 */
final class RecordingMiddleware implements MiddlewareInterface
{
    /** @var string[] */
    public static array $trace = [];

    private string $name;
    private ?string $attributeKey;
    private mixed $attributeValue;
    private ?Response $shortCircuitResponse;

    public function __construct(
        string $name,
        ?string $attributeKey = null,
        mixed $attributeValue = null,
        ?Response $shortCircuitResponse = null
    ) {
        $this->name = $name;
        $this->attributeKey = $attributeKey;
        $this->attributeValue = $attributeValue;
        $this->shortCircuitResponse = $shortCircuitResponse;
    }

    public function handle(Request $request, callable $next): Response
    {
        self::$trace[] = 'before:' . $this->name;

        if ($this->shortCircuitResponse !== null) {
            self::$trace[] = 'short:' . $this->name;
            return $this->shortCircuitResponse;
        }

        if ($this->attributeKey !== null) {
            $request = $request->withAttribute($this->attributeKey, $this->attributeValue);
        }

        $response = $next($request);
        self::$trace[] = 'after:' . $this->name;

        return $response;
    }
}

/**
 * Minimal controller fixture verifying controller-tuple dispatch.
 */
final class SampleRouteController
{
    public function show(Request $request): Response
    {
        return Response::success([
            'id' => $request->routeParam('id'),
            'page' => $request->query('page'),
        ], 'Controller dispatched.');
    }
}

/**
 * Demonstrative validator subclass showing reusable feature validation capability.
 */
final class DemoComplaintSubmissionValidator extends AbstractValidator
{
    protected function rules(): array
    {
        return [
            'title' => 'required|string|min:5|max:200',
            'category_id' => 'required|integer|min:1',
            'priority' => 'optional|nullable|string|in:LOW,MEDIUM,HIGH',
            'is_urgent' => 'optional|boolean',
        ];
    }
}

// =========================================================================
// 1. ROUTER TESTS
// =========================================================================
$router = new Router();
$router->get('/items', static fn (Request $req): Response => Response::success(['verb' => 'GET']));
$router->post('/items', static fn (Request $req): Response => Response::success(['verb' => 'POST'], 'Created', 201));
$router->patch('/items/{id}', static fn (Request $req): Response => Response::success([
    'verb' => 'PATCH',
    'id' => $req->routeParam('id'),
]));
$router->put('/items/{id}', static fn (Request $req): Response => Response::success([
    'verb' => 'PUT',
    'id' => $req->routeParam('id'),
]));
$router->delete('/items/{id}', static fn (Request $req): Response => Response::success([
    'verb' => 'DELETE',
    'id' => $req->routeParam('id'),
]));

m4AssertSame('GET', $router->dispatch(Request::create('GET', '/items'))->getPayload()['data']['verb'] ?? null, 'Router dispatches GET route');
$postRes = $router->dispatch(Request::create('POST', '/items'));
m4AssertSame(201, $postRes->getStatusCode(), 'Router preserves custom 201 status on POST');
m4AssertSame('POST', $postRes->getPayload()['data']['verb'] ?? null, 'Router dispatches POST route');
m4AssertSame('42', $router->dispatch(Request::create('PATCH', '/items/42'))->getPayload()['data']['id'] ?? null, 'Router dispatches PATCH and extracts {id}');
m4AssertSame('PUT', $router->dispatch(Request::create('PUT', '/items/42'))->getPayload()['data']['verb'] ?? null, 'Router dispatches PUT route');
m4AssertSame('99', $router->dispatch(Request::create('DELETE', '/items/99'))->getPayload()['data']['id'] ?? null, 'Router dispatches DELETE route');

// Multiple route parameters & URL decoding
$router->get('/complaints/{complaintId}/reports/{reportId}', static fn (Request $req): Response => Response::success($req->routeParams()));
$multiRes = $router->dispatch(Request::create('GET', '/complaints/15/reports/abc%201'));
m4AssertSame(
    ['complaintId' => '15', 'reportId' => 'abc 1'],
    $multiRes->getPayload()['data'] ?? null,
    'Router extracts multiple URL-decoded route parameters'
);

// Similar route patterns must not conflict regardless of registration order
$routerOrderA = new Router();
$routerOrderA->get('/complaints/{id}', static fn (Request $req): Response => Response::success(['matched' => 'param', 'id' => $req->routeParam('id')]));
$routerOrderA->get('/complaints/summary', static fn (Request $req): Response => Response::success(['matched' => 'static']));
m4AssertSame('static', $routerOrderA->dispatch(Request::create('GET', '/complaints/summary'))->getPayload()['data']['matched'] ?? null, 'Static route wins over {id} even when registered second');
m4AssertSame('77', $routerOrderA->dispatch(Request::create('GET', '/complaints/77'))->getPayload()['data']['id'] ?? null, 'Parameterized {id} still matches numeric segment');

// Route groups & controller tuple dispatch
$router->group('/api/v1', static function (Router $r): void {
    $r->group('/demo', static function (Router $nested): void {
        $nested->get('/records/{id}', [SampleRouteController::class, 'show']);
    });
});
$ctrlRes = $router->dispatch(Request::create('GET', '/api/v1/demo/records/18?page=3'));
m4AssertSame('18', $ctrlRes->getPayload()['data']['id'] ?? null, 'Grouped controller tuple receives route parameter');
m4AssertSame('3', $ctrlRes->getPayload()['data']['page'] ?? null, 'Grouped controller tuple receives URI query parameter');

// 404 Not Found
$notFoundCode = null;
try {
    $router->dispatch(Request::create('GET', '/does-not-exist'));
} catch (HttpException $e) {
    $notFoundCode = $e->getStatusCode();
}
m4AssertSame(404, $notFoundCode, 'Unknown route throws HttpException 404');

// 405 Method Not Allowed with allowed_methods
$methodNotAllowedCode = null;
$allowedMethods = [];
try {
    $router->dispatch(Request::create('DELETE', '/items'));
} catch (HttpException $e) {
    $methodNotAllowedCode = $e->getStatusCode();
    $allowedMethods = $e->getErrors()['allowed_methods'] ?? [];
}
m4AssertSame(405, $methodNotAllowedCode, 'Unsupported method on existing path throws HttpException 405');
m4AssertSame(['GET', 'POST'], $allowedMethods, '405 error reports allowed HTTP methods for matched path');

// =========================================================================
// 2. MIDDLEWARE PIPELINE & CORS TESTS
// =========================================================================
RecordingMiddleware::$trace = [];
$pipelineRouter = new Router();
$pipelineRouter->addGlobalMiddleware(new RecordingMiddleware('global-1', 'step1', 'alpha'));
$pipelineRouter->addGlobalMiddleware(new RecordingMiddleware('global-2', 'step2', 'beta'));

$pipelineRouter->group('/v1', static function (Router $r): void {
    $r->get(
        '/pipeline-check',
        static function (Request $req): Response {
            RecordingMiddleware::$trace[] = 'handler';
            return Response::success([
                'step1' => $req->attribute('step1'),
                'step2' => $req->attribute('step2'),
                'routeAttr' => $req->attribute('routeAttr'),
            ]);
        },
        [new RecordingMiddleware('route-1', 'routeAttr', 'gamma')]
    );
}, [new RecordingMiddleware('group-1')]);

$pipeRes = $pipelineRouter->dispatch(Request::create('GET', '/v1/pipeline-check'));
m4AssertSame(
    [
        'before:global-1',
        'before:global-2',
        'before:group-1',
        'before:route-1',
        'handler',
        'after:route-1',
        'after:group-1',
        'after:global-2',
        'after:global-1',
    ],
    RecordingMiddleware::$trace,
    'Middleware executes in FIFO request / LIFO response order across global, group, and route layers'
);
m4AssertSame(
    ['step1' => 'alpha', 'step2' => 'beta', 'routeAttr' => 'gamma'],
    $pipeRes->getPayload()['data'] ?? null,
    'Middleware forwards modified Request attributes downstream'
);

// Middleware short-circuiting
RecordingMiddleware::$trace = [];
$shortPipeline = new MiddlewarePipeline([
    new RecordingMiddleware('first'),
    new RecordingMiddleware('blocker', null, null, Response::error('Blocked early.', 403)),
    new RecordingMiddleware('never-runs'),
]);
$handlerInvoked = false;
$shortRes = $shortPipeline->process(
    Request::create('GET', '/blocked'),
    static function (Request $req) use (&$handlerInvoked): Response {
        $handlerInvoked = true;
        return Response::success();
    }
);
m4AssertSame(403, $shortRes->getStatusCode(), 'Short-circuit middleware returns early response');
m4AssertSame(false, $handlerInvoked, 'Short-circuit middleware prevents handler execution');
m4AssertSame(['before:first', 'before:blocker', 'short:blocker', 'after:first'], RecordingMiddleware::$trace, 'Short-circuit middleware skips downstream middleware');

// Exception propagation through middleware
$exPipeline = new MiddlewarePipeline([new RecordingMiddleware('outer')]);
$propagated = false;
try {
    $exPipeline->process(Request::create('GET', '/boom'), static function (): Response {
        throw HttpException::badRequest('Boom');
    });
} catch (HttpException $e) {
    $propagated = $e->getStatusCode() === 400 && $e->getMessage() === 'Boom';
}
m4Assert($propagated, 'Middleware pipeline propagates exceptions cleanly');

// CorsMiddleware explicit origins & preflight
$cors = new CorsMiddleware(['http://localhost:8080', 'http://campusfix-api.local']);
$preflight = $cors->handle(
    Request::create('OPTIONS', '/api/v1/complaints', [], [], ['Origin' => 'http://localhost:8080']),
    static fn (): Response => Response::success()
);
m4AssertSame(204, $preflight->getStatusCode(), 'CorsMiddleware OPTIONS preflight returns 204');
m4AssertSame('http://localhost:8080', $preflight->getHeaders()['Access-Control-Allow-Origin'] ?? null, 'CorsMiddleware echoes matching configured Origin');
m4Assert(str_contains($preflight->getHeaders()['Access-Control-Allow-Headers'] ?? '', 'Authorization'), 'CorsMiddleware allows Authorization header');
m4AssertSame('Origin', $preflight->getHeaders()['Vary'] ?? null, 'CorsMiddleware adds Vary: Origin for explicit origins');

// =========================================================================
// 3. REQUEST VALIDATION TESTS
// =========================================================================
$validInput = [
    'name' => 'Sazzad Hossain',
    'email' => 'reporter@umy.ac.id',
    'age' => 21,
    'category_id' => '3',
    'status' => 'UNDER_REVIEW',
    'is_active' => true,
    'remark' => null,
    'password' => 'SecretPass123',
    'password_confirmation' => 'SecretPass123',
];
$validRules = [
    'name' => 'required|string|min:3|max:150',
    'email' => 'required|email|max:191',
    'age' => 'required|integer|min:17|max:99',
    'category_id' => 'required|integer|min:1',
    'status' => 'required|string|in:UNDER_REVIEW,ASSIGNED_IN_PROGRESS,COMPLETED,CLOSED',
    'is_active' => 'required|boolean',
    'remark' => 'optional|nullable|string|max:500',
    'optional_note' => 'optional|string|max:100',
    'password' => 'required|string|min:8|confirmed',
];
$validResult = Validator::validate($validInput, $validRules);
m4Assert($validResult->isValid(), 'Validator passes completely valid payload');
m4Assert(
    array_key_exists('remark', $validResult->validated()) && $validResult->validated()['remark'] === null,
    'Validator preserves nullable field as null'
);
m4Assert(!array_key_exists('optional_note', $validResult->validated()), 'Validator omits absent optional field');

// Multiple simultaneous errors + no silent coercion of invalid types
$badInput = [
    'name' => 'A', // too short (min 3)
    'email' => 'not-an-email',
    'age' => '21abc', // invalid integer must NOT coerce to 21
    'status' => 'INVALID_STATUS',
    'is_active' => 'yes', // invalid boolean must NOT coerce
    'password' => 'SecretPass123',
    'password_confirmation' => 'DifferentPass',
    // title is missing (required)
];
$badRules = [
    'title' => 'required|string',
    'name' => 'required|string|min:3',
    'email' => 'required|email',
    'age' => 'required|integer',
    'status' => 'required|in:UNDER_REVIEW,CLOSED',
    'is_active' => 'required|boolean',
    'password' => 'required|string|confirmed',
];
$badResult = Validator::validate($badInput, $badRules);
m4Assert($badResult->fails(), 'Validator fails on multiple invalid/missing fields');
$badErrors = $badResult->errors();
m4Assert(isset($badErrors['title'], $badErrors['name'], $badErrors['email'], $badErrors['age'], $badErrors['status'], $badErrors['is_active'], $badErrors['password']), 'Validator returns all 7 field errors simultaneously');

// Max length error
$maxLenResult = Validator::validate(['title' => '123456'], ['title' => 'required|string|max:5']);
m4Assert(isset($maxLenResult->errors()['title']), 'Validator rejects string exceeding max length');

// validateOrFail throws 422 HttpException
$validationExceptionCode = null;
$validationExceptionErrors = [];
try {
    Validator::validateOrFail(['email' => 'bad'], ['email' => 'required|email', 'name' => 'required|string']);
} catch (HttpException $e) {
    $validationExceptionCode = $e->getStatusCode();
    $validationExceptionErrors = $e->getErrors();
}
m4AssertSame(422, $validationExceptionCode, 'Validator::validateOrFail throws 422 HttpException');
m4Assert(isset($validationExceptionErrors['email'], $validationExceptionErrors['name']), '422 HttpException includes structured field errors');

// AbstractValidator concrete subclass check
$demoValidator = new DemoComplaintSubmissionValidator();
$demoValidated = $demoValidator->validateOrFail([
    'title' => 'Broken classroom projector',
    'category_id' => 6,
    'priority' => 'HIGH',
    'is_urgent' => false,
]);
m4AssertSame(6, $demoValidated['category_id'] ?? null, 'AbstractValidator subclass validates and preserves input');

// =========================================================================
// 4. REQUEST, RESPONSE & ERROR HANDLER TESTS
// =========================================================================
$emptyJsonReq = Request::createFromRaw('POST', '/api/v1/test/', '', ['Content-Type' => 'application/json']);
m4AssertSame([], $emptyJsonReq->body(), 'Request handles empty JSON body as empty array');
m4AssertSame('/api/v1/test', $emptyJsonReq->path(), 'Request normalizes path by stripping trailing slash');

$formReq = Request::createFromRaw('POST', '/api/v1/form?tag=electrical', 'name=Test+User&role=REPORTER', [
    'Content-Type' => 'application/x-www-form-urlencoded',
]);
m4AssertSame('Test User', $formReq->body('name'), 'Request parses form-urlencoded body');
m4AssertSame('electrical', $formReq->query('tag'), 'Request extracts query parameter from URI');

$malformedThrew = false;
try {
    Request::createFromRaw('POST', '/api/v1/test', '{"broken":', ['Content-Type' => 'application/json']);
} catch (HttpException $e) {
    $malformedThrew = $e->getStatusCode() === 400;
}
m4Assert($malformedThrew, 'Request rejects malformed JSON with 400 HttpException');

$internalRes = ErrorHandler::handleException(new RuntimeException('SQL: SELECT * FROM users WHERE password_hash=...'), false);
m4AssertSame(500, $internalRes->getStatusCode(), 'ErrorHandler returns 500 for unexpected Throwable');
m4AssertSame([], $internalRes->getPayload()['errors'] ?? null, 'ErrorHandler hides stack trace and SQL details when debug=false');
m4Assert(isset($internalRes->getPayload()['meta']['timestamp']), 'Error envelope contains meta.timestamp');

// =========================================================================
// 5. APPLICATION INTEGRATION TESTS (ROUTER + HEALTH ENDPOINT)
// =========================================================================
$app = new Application($basePath, true);
m4Assert(count($app->router()->routes()) >= 1, 'Application loads routes/api.php into Router');

$healthRes = $app->handle(Request::create('GET', '/api/v1/health'));
$healthPayload = $healthRes->getPayload();
m4AssertSame(200, $healthRes->getStatusCode(), 'Integration: GET /api/v1/health returns 200');
m4AssertSame('ok', $healthPayload['data']['status'] ?? null, 'Integration: health payload status is ok');
m4Assert(isset($healthRes->getHeaders()['Access-Control-Allow-Origin']), 'Integration: health response includes CORS headers');

$unknownRes = $app->handle(Request::create('GET', '/api/v1/nonexistent'));
m4AssertSame(404, $unknownRes->getStatusCode(), 'Integration: unknown endpoint returns 404');
m4Assert(isset($unknownRes->getHeaders()['Access-Control-Allow-Origin']), 'Integration: 404 response preserves CORS headers');

$badMethodRes = $app->handle(Request::create('DELETE', '/api/v1/health'));
m4AssertSame(405, $badMethodRes->getStatusCode(), 'Integration: unsupported method on /api/v1/health returns 405');
m4AssertSame(['GET'], $badMethodRes->getPayload()['errors']['allowed_methods'] ?? [], 'Integration: 405 response lists GET in allowed_methods');

$preflightAppRes = $app->handle(Request::create('OPTIONS', '/api/v1/health'));
m4AssertSame(204, $preflightAppRes->getStatusCode(), 'Integration: OPTIONS /api/v1/health returns 204');

echo sprintf("\nMilestone 4 Summary: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
