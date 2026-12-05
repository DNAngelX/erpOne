<?php

namespace App\Modules\SettingsTenant\Application;

use App\Modules\SettingsTenant\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ListStores
{
    /** @return LengthAwarePaginator<int, Store> */
    public function execute(string $sort, int $page, int $pageSize): LengthAwarePaginator
    {
        $direction = $sort === '-name' ? 'desc' : 'asc';

        return Store::query()
            ->orderBy('name', $direction)
            ->orderBy('id', $direction)
            ->paginate($pageSize, ['id', 'source_id', 'type', 'store_identifier', 'name'], 'page', $page);
    }
}
