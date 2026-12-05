<?php

namespace App\Modules\SettingsUnits\Application;

use App\Modules\SettingsUnits\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ListUnits
{
    /** @return LengthAwarePaginator<int, Unit> */
    public function execute(int $page, int $pageSize): LengthAwarePaginator
    {
        return Unit::query()
            ->with('names:id,unit_id,language,name')
            ->orderBy('iso_code')
            ->orderBy('id')
            ->paginate($pageSize, ['id', 'iso_code'], 'page', $page);
    }
}
