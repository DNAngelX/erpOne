<?php

namespace App\Modules\SettingsUnits\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\SettingsUnits\Application\ListUnits;
use Illuminate\Http\JsonResponse;

final class UnitController
{
    public function index(UnitIndexRequest $request, ListUnits $list): JsonResponse
    {
        $units = $list->execute(
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, UnitResource::collection($units->items())->resolve($request), meta: [
            'page' => $units->currentPage(),
            'per_page' => $units->perPage(),
            'total' => $units->total(),
            'last_page' => $units->lastPage(),
        ]);
    }
}
