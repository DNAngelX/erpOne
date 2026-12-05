<?php

namespace App\Modules\SettingsTenant\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\SettingsTenant\Application\ListStores;
use Illuminate\Http\JsonResponse;

final class StoreController
{
    public function index(StoreIndexRequest $request, ListStores $list): JsonResponse
    {
        $stores = $list->execute(
            $request->validated('sort', 'name'),
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, StoreResource::collection($stores->items())->resolve($request), meta: [
            'page' => $stores->currentPage(),
            'per_page' => $stores->perPage(),
            'total' => $stores->total(),
            'last_page' => $stores->lastPage(),
        ]);
    }
}
