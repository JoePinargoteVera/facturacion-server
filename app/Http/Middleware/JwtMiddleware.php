<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tymon\JWTAuth\Facades\JWTAuth;

class JwtMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();

            if (! $user) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }

            app(AuthManager::class)->guard('api')->setUser($user);
            $request->setUserResolver(static fn () => $user);
        } catch (\Throwable $th) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
