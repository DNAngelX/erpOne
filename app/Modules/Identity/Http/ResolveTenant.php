<?php

namespace App\Modules\Identity\Http;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ResolveTenant
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = strtolower((string) $request->header('X-Tenant-ID'));
        $user = $request->user();

        abort_unless(Str::isUlid($tenantId)
            && $user?->tokenCan('tenant:'.$tenantId)
            && TenantAccess::allows($user->getKey(), $tenantId), 403);

        return $this->context->run($tenantId, fn () => $next($request));
    }
}
