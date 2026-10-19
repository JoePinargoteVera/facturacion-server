<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RestrictCustomerPortalToWeb
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('desktop')) {
            return response()->json([
                'message' => 'El portal de clientes está disponible únicamente en la versión web.',
            ], Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }
}
