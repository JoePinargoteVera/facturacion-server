<?php

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\JwtMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
        $middleware->alias(['jwt' => JwtMiddleware::class, 'permission' => CheckPermission::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
        if ($exceptions instanceof ValidationException) {
            $exceptions->renderable(function (ValidationException $e) {
                return ApiResponse::error('Error de validacion', $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            });
        }

        if ($exceptions instanceof AuthenticationException) {
            $exceptions->renderable(function (AuthenticationException $e) {
                return ApiResponse::error('No autenticado', $e->getMessage(), Response::HTTP_UNAUTHORIZED);
            });
        }

        if ($exceptions instanceof AuthorizationException) {
            $exceptions->renderable(function (AuthorizationException $e) {
                return ApiResponse::error('No autorizado', $e->getMessage(), Response::HTTP_FORBIDDEN);
            });
        }

        if ($exceptions instanceof ModelNotFoundException) {
            $exceptions->renderable(function (ModelNotFoundException $e) {
                return ApiResponse::error('Rescurso no encontrado', $e->getMessage(), Response::HTTP_NOT_FOUND);
            });
        }

        $exceptions->renderable(function (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor', app()->isLocal() ? $e->getMessage() : null, Response::HTTP_INTERNAL_SERVER_ERROR);
        });
    })->create();
