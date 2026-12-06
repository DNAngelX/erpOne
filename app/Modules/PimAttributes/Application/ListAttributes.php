<?php

namespace App\Modules\PimAttributes\Application;

use App\Modules\PimAttributes\Models\AttributeDefinition;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ListAttributes
{
    /** @return LengthAwarePaginator<int, AttributeDefinition> */
    public function execute(int $page, int $pageSize, string $sort): LengthAwarePaginator
    {
        $direction = $sort === '-position' ? 'desc' : 'asc';

        return AttributeDefinition::query()
            ->with('names:id,attribute_id,language,name')
            ->orderBy('position', $direction)
            ->orderBy('id', $direction)
            ->paginate($pageSize, [
                'id',
                'backend_name',
                'position',
                'amazon_attribute',
                'fruugo_attribute',
                'la_redoute_attribute',
                'type_of_selection_in_online_store',
            ], 'page', $page);
    }
}
