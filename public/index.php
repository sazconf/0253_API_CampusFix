<?php

declare(strict_types=1);

use App\Application;
use App\Utils\Request;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new Application(dirname(__DIR__));
$app->registerErrorHandlers();

try {
    $request = Request::capture();
    $response = $app->handle($request);
} catch (Throwable $exception) {
    $response = $app->handleException($exception);
}

$response->send();
