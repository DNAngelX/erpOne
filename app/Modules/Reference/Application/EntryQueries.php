<?php

namespace App\Modules\Reference\Application;

use App\Modules\Reference\Models\Entry;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class EntryQueries
{
    /** @return LengthAwarePaginator<int, Entry> */
    public function paginate(?string $status, string $sort, int $page, int $pageSize): LengthAwarePaginator
    {
        [$column, $direction] = match ($sort) {
            'name' => ['name', 'asc'],
            '-name' => ['name', 'desc'],
            'created_at' => ['created_at', 'asc'],
            default => ['created_at', 'desc'],
        };

        return Entry::query()->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderBy($column, $direction)->orderBy('id', $direction)->paginate($pageSize, ['*'], 'page', $page);
    }

    public function find(string $id): Entry
    {
        return Entry::query()->findOrFail(strtolower($id));
    }
}
