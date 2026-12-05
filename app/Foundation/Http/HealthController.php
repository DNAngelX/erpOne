<?php

namespace App\Foundation\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HealthController
{
    public function __invoke(Request $request): JsonResponse
    {
        return ApiResponse::success($request, ['status' => 'ok']);
    }
}
