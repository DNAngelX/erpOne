<?php

namespace App\Modules\Identity\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\Identity\Application\ListRoles;
use Illuminate\Http\JsonResponse;

final class RoleController
{
    public function index(RoleIndexRequest $request, ListRoles $list): JsonResponse
    {
        $roles = $list->execute(
            $request->validated('sort', 'name'),
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, RoleResource::collection($roles->items())->resolve($request), meta: [
            'page' => $roles->currentPage(),
            'per_page' => $roles->perPage(),
            'total' => $roles->total(),
            'last_page' => $roles->lastPage(),
        ]);
    }
}
