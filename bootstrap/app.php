<?php

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\JwtMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
        $middleware->alias([
            'jwt' => JwtMiddleware::class,
            'permission' => CheckPermission::class,
            'admin' => EnsureAdminRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $e, Request $request) {
            return ApiResponse::error('Error de validacion', $e->errors(), Response::HTTP_UNPROCESSABLE_ENTITY);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return ApiResponse::error('No autenticado', $e->getMessage(), Response::HTTP_UNAUTHORIZED);
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            return ApiResponse::error('No autorizado', $e->getMessage(), Response::HTTP_FORBIDDEN);
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            return ApiResponse::error('Recurso no encontrado', $e->getMessage(), Response::HTTP_NOT_FOUND);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            return ApiResponse::error('Recurso no encontrado', $e->getMessage(), Response::HTTP_NOT_FOUND);
        });

        $exceptions->render(function (\Throwable $e, Request $request) {
            return ApiResponse::error(
                'Error interno del servidor',
                app()->isLocal() ? $e->getMessage() : null,
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        });
    })->create();
