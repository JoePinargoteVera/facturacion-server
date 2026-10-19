<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use App\Services\Auth\WebAuthCookies;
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
            $bearerToken = $request->bearerToken();
            $cookieToken = app(WebAuthCookies::class)->businessAccessToken($request);
            $token = $bearerToken ?: $cookieToken;
            $user = $token
                ? JWTAuth::setToken($token)->authenticate()
                : null;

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
