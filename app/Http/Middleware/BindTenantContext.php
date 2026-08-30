<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BindTenantContext
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = $request->user()?->company_id;

        if (! is_string($companyId) || $companyId === '') {
            return response()->json(['message' => 'El usuario no tiene una empresa activa.'], 403);
        }

        $this->tenantContext->activate($companyId);

        try {
            return $next($request);
        } finally {
            // Los workers persistentes no deben heredar el tenant del request anterior.
            $this->tenantContext->clear();
        }
    }
}
