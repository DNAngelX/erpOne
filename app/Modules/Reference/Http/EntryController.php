<?php

namespace App\Modules\Reference\Http;

use App\Foundation\Http\ApiResponse;
use App\Modules\Reference\Application\CreateEntry;
use App\Modules\Reference\Application\EntryQueries;
use App\Modules\Reference\Domain\EntryStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EntryController
{
    public function index(EntryIndexRequest $request, EntryQueries $queries): JsonResponse
    {
        $entries = $queries->paginate(
            $request->validated('filter.status'),
            $request->validated('sort', '-created_at'),
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', 25),
        );

        return ApiResponse::success($request, EntryResource::collection($entries->items())->resolve($request), meta: [
            'page' => $entries->currentPage(),
            'per_page' => $entries->perPage(),
            'total' => $entries->total(),
            'last_page' => $entries->lastPage(),
        ]);
    }

    public function show(Request $request, string $entry, EntryQueries $queries): JsonResponse
    {
        return ApiResponse::success($request, EntryResource::make($queries->find($entry))->resolve($request));
    }

    public function store(EntryCreateRequest $request, CreateEntry $action): JsonResponse
    {
        $entry = $action->execute($request->user()->getKey(), $request->validated('name'), EntryStatus::from($request->validated('status', 'open')));

        return ApiResponse::success($request, EntryResource::make($entry)->resolve($request), 201)
            ->header('Location', route('api.v1.entries.show', $entry, absolute: false));
    }
}
