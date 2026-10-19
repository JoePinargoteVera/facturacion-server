<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

final class WebAuthCookies
{
    public function isCookieTransport(Request $request): bool
    {
        return strtolower((string) $request->header((string) config('web_auth.transport_header'))) ===
            (string) config('web_auth.transport_value');
    }

    public function businessAccessToken(Request $request): ?string
    {
        return $this->isCookieTransport($request)
            ? $this->cookieValue($request, 'business_access')
            : null;
    }

    public function businessRefreshToken(Request $request): ?string
    {
        return $this->isCookieTransport($request)
            ? $this->cookieValue($request, 'business_refresh')
            : null;
    }

    public function portalAccessToken(Request $request): ?string
    {
        return $this->isCookieTransport($request)
            ? $this->cookieValue($request, 'portal_access')
            : null;
    }

    public function portalRefreshToken(Request $request): ?string
    {
        return $this->isCookieTransport($request)
            ? $this->cookieValue($request, 'portal_refresh')
            : null;
    }

    public function attachBusinessTokens(
        JsonResponse $response,
        string $accessToken,
        string $refreshToken,
        int $accessMinutes,
        int $refreshMinutes,
    ): JsonResponse {
        $response->headers->setCookie($this->makeCookie('business_access', $accessToken, $accessMinutes));
        $response->headers->setCookie($this->makeCookie('business_refresh', $refreshToken, $refreshMinutes));

        return $response;
    }

    public function attachPortalTokens(
        JsonResponse $response,
        string $accessToken,
        string $refreshToken,
        int $accessMinutes,
        int $refreshMinutes,
    ): JsonResponse {
        $response->headers->setCookie($this->makeCookie('portal_access', $accessToken, $accessMinutes));
        $response->headers->setCookie($this->makeCookie('portal_refresh', $refreshToken, $refreshMinutes));

        return $response;
    }

    public function clearBusinessTokens(JsonResponse $response): JsonResponse
    {
        $response->headers->setCookie($this->makeCookie('business_access', '', -2628000));
        $response->headers->setCookie($this->makeCookie('business_refresh', '', -2628000));

        return $response;
    }

    public function clearPortalTokens(JsonResponse $response): JsonResponse
    {
        $response->headers->setCookie($this->makeCookie('portal_access', '', -2628000));
        $response->headers->setCookie($this->makeCookie('portal_refresh', '', -2628000));

        return $response;
    }

    private function cookieValue(Request $request, string $key): ?string
    {
        $value = $request->cookie((string) config("web_auth.cookie.{$key}"));

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function makeCookie(string $key, string $value, int $minutes): Cookie
    {
        $sameSite = (string) config('web_auth.cookie.same_site', 'lax');
        if (! in_array($sameSite, ['lax', 'strict', 'none'], true)) {
            $sameSite = 'lax';
        }

        return cookie(
            (string) config("web_auth.cookie.{$key}"),
            $value,
            $minutes,
            (string) config('web_auth.cookie.path', '/api'),
            config('web_auth.cookie.domain'),
            (bool) config('web_auth.cookie.secure', false) || $sameSite === 'none',
            true,
            false,
            $sameSite,
        );
    }
}
