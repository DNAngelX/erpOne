<?php

namespace App\Modules\Identity\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\Identity\Application\IssueToken;
use App\Modules\Identity\Application\RevokeToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SessionController
{
    public function store(LoginRequest $request, IssueToken $action): JsonResponse
    {
        $data = $request->validated();

        return ApiResponse::success($request, $action->execute($data['email'], $data['password'], $data['tenant_id']), 201)
            ->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, RevokeToken $action): Response
    {
        $action->execute($request->user());

        return response()->noContent();
    }
}
