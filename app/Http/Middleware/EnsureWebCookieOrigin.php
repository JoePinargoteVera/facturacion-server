<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\WebAuthCookies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureWebCookieOrigin
{
    public function __construct(private readonly WebAuthCookies $webCookies) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->webCookies->isCookieTransport($request) || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $origin = rtrim((string) $request->headers->get('Origin'), '/');
        $allowedOrigins = config('web_auth.allowed_origins', []);

        if ($origin === '' || ! is_array($allowedOrigins) || ! in_array($origin, $allowedOrigins, true)) {
            return response()->json(['message' => 'Origen no autorizado para la sesión web.'], 403);
        }

        return $next($request);
    }
}
