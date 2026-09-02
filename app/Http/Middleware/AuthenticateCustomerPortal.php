<?php

namespace App\Http\Middleware;

use App\Models\CustomerPortalSession;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCustomerPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();
        $session = is_string($plainToken) && $plainToken !== ''
            ? CustomerPortalSession::query()
                ->where('access_token_hash', hash('sha256', $plainToken))
                ->whereNotNull('verified_at')
                ->where('session_expires_at', '>', now())
                ->first()
            : null;

        if (! $session) {
            return new JsonResponse(['message' => 'La sesión del portal no es válida o ya expiró.'], 401);
        }

        $session->forceFill(['last_used_at' => now()])->save();
        $request->attributes->set('customerPortalSession', $session);

        return $next($request);
    }
}
