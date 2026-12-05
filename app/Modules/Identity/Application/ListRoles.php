<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Models\Role;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ListRoles
{
    /** @return LengthAwarePaginator<int, Role> */
    public function execute(string $sort, int $page, int $pageSize): LengthAwarePaginator
    {
        $direction = $sort === '-name' ? 'desc' : 'asc';

        return Role::query()
            ->orderBy('name', $direction)
            ->orderBy('id', $direction)
            ->paginate($pageSize, ['id', 'name'], 'page', $page);
    }
}
