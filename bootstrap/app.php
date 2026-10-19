<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateCustomerPortal;
use App\Http\Middleware\BindTenantContext;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureIdempotentRequest;
use App\Http\Middleware\EnsureWebCookieOrigin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\JwtMiddleware;
use App\Http\Middleware\RestrictCustomerPortalToWeb;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->append(EnsureWebCookieOrigin::class);
        $middleware->alias([
            'jwt' => JwtMiddleware::class,
            'tenant' => BindTenantContext::class,
            'permission' => CheckPermission::class,
            'admin' => EnsureAdminRole::class,
            'idempotency' => EnsureIdempotentRequest::class,
            'customer.portal' => AuthenticateCustomerPortal::class,
            'web.portal' => RestrictCustomerPortalToWeb::class,
        ]);
        $middleware->prependToPriorityList(SubstituteBindings::class, JwtMiddleware::class);
        $middleware->appendToPriorityList(JwtMiddleware::class, BindTenantContext::class);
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

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            return ApiResponse::error(
                Response::$statusTexts[$e->getStatusCode()] ?? 'Error HTTP',
                $e->getMessage(),
                $e->getStatusCode(),
            );
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            return ApiResponse::error(
                'Error interno del servidor',
                app()->isLocal() ? $e->getMessage() : null,
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        });
    })->create();
