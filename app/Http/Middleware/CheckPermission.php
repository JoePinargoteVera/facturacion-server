<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $permission)
    {
        $user = $request->user();
        $permissions = array_filter(explode('|', $permission));

        if ($user?->isAdmin()) {
            return $next($request);
        }

        if (! $user || ! collect($permissions)->contains(fn (string $item) => $user->hasPermission($item))) {
            return response()->json([
                'message' => 'No tienes permisos para realizar esta accion',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
