<?php

namespace App\Modules\Identity\Http;

use App\Foundation\Http\ApiResponse;
use App\Foundation\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CurrentIdentityController
{
    public function __invoke(Request $request, TenantContext $tenant): JsonResponse
    {
        return ApiResponse::success($request, [
            'id' => $request->user()->getAuthIdentifier(),
            'tenant_id' => $tenant->id(),
        ])->header('Cache-Control', 'no-store');
    }
}
