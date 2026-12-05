<?php

namespace App\Modules\SettingsVat\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\SettingsVat\Application\VatSettingsQueries;
use Illuminate\Http\JsonResponse;

final class VatSettingsController
{
    public function effective(EffectiveVatRequest $request, VatSettingsQueries $queries): JsonResponse
    {
        $locationId = strtolower($request->validated('location_id'));
        $configuration = $queries->effective($locationId, (int) $request->validated('country_id'), $request->validated('date'));

        return ApiResponse::success($request, VatConfigurationResource::make($configuration)->resolve($request));
    }

    public function postingAccounts(PostingAccountIndexRequest $request, VatSettingsQueries $queries): JsonResponse
    {
        $accounts = $queries->postingAccounts(
            strtolower($request->validated('location_id')),
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, PostingAccountResource::collection($accounts->items())->resolve($request), meta: [
            'page' => $accounts->currentPage(),
            'per_page' => $accounts->perPage(),
            'total' => $accounts->total(),
            'last_page' => $accounts->lastPage(),
        ]);
    }
}
