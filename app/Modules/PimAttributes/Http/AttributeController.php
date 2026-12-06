<?php

namespace App\Modules\PimAttributes\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\PimAttributes\Application\ListAttributes;
use Illuminate\Http\JsonResponse;

final class AttributeController
{
    public function index(AttributeIndexRequest $request, ListAttributes $list): JsonResponse
    {
        $attributes = $list->execute(
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
            (string) $request->validated('sort', 'position'),
        );

        return ApiResponse::success($request, AttributeResource::collection($attributes->items())->resolve($request), meta: [
            'page' => $attributes->currentPage(),
            'per_page' => $attributes->perPage(),
            'total' => $attributes->total(),
            'last_page' => $attributes->lastPage(),
        ]);
    }
}
