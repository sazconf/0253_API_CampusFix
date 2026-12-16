<?php

declare(strict_types=1);

use App\Controllers\AssignmentController;
use App\Controllers\AuthController;
use App\Controllers\CategoryController;
use App\Controllers\ComplaintController;
use App\Controllers\CompletionWorkflowController;
use App\Controllers\DashboardController;
use App\Controllers\HealthController;
use App\Controllers\NotificationController;
use App\Controllers\UserController;
use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use App\Routing\Router;

/**
 * CampusFix API route definitions (mounted under Config::get('app.api_prefix')).
 */
return static function (Router $router): void {
    $router->get('/health', [HealthController::class, 'check']);

    $router->group('/auth', static function (Router $auth): void {
        $auth->post('/register', [AuthController::class, 'register']);
        $auth->post('/login', [AuthController::class, 'login']);
        $auth->post('/refresh', [AuthController::class, 'refresh']);
        $auth->post('/logout', [AuthController::class, 'logout'], [new AuthMiddleware()]);
    });

    $router->get('/categories', [CategoryController::class, 'index'], [
        new AuthMiddleware(),
        new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
    ]);

    $router->group('/complaints', static function (Router $complaints): void {
        $complaints->get('', [ComplaintController::class, 'index'], [
            new RoleMiddleware(['REPORTER', 'ADMIN']),
        ]);
        $complaints->post('', [ComplaintController::class, 'store'], [
            new RoleMiddleware(['REPORTER', 'ADMIN']),
        ]);
        $complaints->get('/{id}', [ComplaintController::class, 'show'], [
            new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
        ]);
        $complaints->patch('/{id}', [ComplaintController::class, 'update'], [
            new RoleMiddleware(['ADMIN']),
        ]);
        $complaints->delete('/{id}', [ComplaintController::class, 'destroy'], [
            new RoleMiddleware(['ADMIN']),
        ]);
        $complaints->post('/{id}/assign', [AssignmentController::class, 'assign'], [
            new RoleMiddleware(['ADMIN']),
        ]);
        $complaints->post('/{id}/completion-report', [CompletionWorkflowController::class, 'submitReport'], [
            new RoleMiddleware(['TECHNICIAN']),
        ]);
        $complaints->get('/{id}/completion-reports', [CompletionWorkflowController::class, 'listReports'], [
            new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
        ]);
        $complaints->patch('/{id}/status', [CompletionWorkflowController::class, 'updateStatus'], [
            new RoleMiddleware(['ADMIN']),
        ]);
        $complaints->post('/{id}/rework', [CompletionWorkflowController::class, 'requestRework'], [
            new RoleMiddleware(['ADMIN']),
        ]);
        $complaints->get('/{id}/history', [CompletionWorkflowController::class, 'history'], [
            new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
        ]);
        $complaints->get('/{id}/photo', [CompletionWorkflowController::class, 'complaintPhoto'], [
            new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
        ]);
    }, [new AuthMiddleware()]);

    $router->get('/completion-reports/{id}/photo', [CompletionWorkflowController::class, 'completionReportPhoto'], [
        new AuthMiddleware(),
        new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
    ]);

    $router->group('/notifications', static function (Router $notifications): void {
        $notifications->get('', [NotificationController::class, 'index']);
        $notifications->patch('/{id}/read', [NotificationController::class, 'markRead']);
    }, [new AuthMiddleware(), new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN'])]);

    $router->get('/dashboard', [DashboardController::class, 'show'], [
        new AuthMiddleware(),
        new RoleMiddleware(['REPORTER', 'ADMIN', 'TECHNICIAN']),
    ]);

    $router->get('/technician/tasks', [AssignmentController::class, 'tasks'], [
        new AuthMiddleware(),
        new RoleMiddleware(['TECHNICIAN']),
    ]);

    $router->group('/users', static function (Router $users): void {
        $users->get('', [UserController::class, 'index']);
        $users->post('', [UserController::class, 'store']);
        $users->get('/{id}', [UserController::class, 'show']);
        $users->patch('/{id}', [UserController::class, 'update']);
        $users->patch('/{id}/status', [UserController::class, 'updateStatus']);
        $users->delete('/{id}', [UserController::class, 'destroy']);
    }, [new AuthMiddleware(), new RoleMiddleware(['ADMIN'])]);
};
