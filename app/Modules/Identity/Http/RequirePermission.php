<?php

namespace App\Modules\Identity\Http;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        abort_unless(TenantAccess::allows($request->user()->getKey(), app(TenantContext::class)->id(), $permission), 403);

        return $next($request);
    }
}
