<?php

namespace App\Http\Middleware;

use App\Models\CustomerPortalSession;
use App\Services\Auth\WebAuthCookies;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCustomerPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken() ?: app(WebAuthCookies::class)->portalAccessToken($request);
        $session = is_string($plainToken) && $plainToken !== ''
            ? CustomerPortalSession::query()
                ->with('account.partner.company')
                ->where('access_token_hash', hash('sha256', $plainToken))
                ->whereNotNull('customer_portal_account_id')
                ->whereNotNull('verified_at')
                ->where('session_expires_at', '>', now())
                ->first()
            : null;

        if (! $session || ! $session->account?->email_verified_at || ! $session->account->partner?->active) {
            return new JsonResponse(['message' => 'La sesión del portal no es válida o ya expiró.'], 401);
        }

        $session->forceFill(['last_used_at' => now()])->save();
        $request->attributes->set('customerPortalSession', $session);
        $request->attributes->set('customerPortalAccount', $session->account);
        $request->attributes->set('customerPortalPartner', $session->account->partner);

        return $next($request);
    }
}
