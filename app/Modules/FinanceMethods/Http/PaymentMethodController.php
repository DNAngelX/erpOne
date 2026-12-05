<?php

namespace App\Modules\FinanceMethods\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\FinanceMethods\Application\PaymentMethodCatalog;
use Illuminate\Http\JsonResponse;

final class PaymentMethodController
{
    public function index(PaymentMethodIndexRequest $request, PaymentMethodCatalog $list): JsonResponse
    {
        $methods = $list->page(
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, PaymentMethodResource::collection($methods->items())->resolve($request), meta: [
            'page' => $methods->currentPage(),
            'per_page' => $methods->perPage(),
            'total' => $methods->total(),
            'last_page' => $methods->lastPage(),
        ]);
    }
}
