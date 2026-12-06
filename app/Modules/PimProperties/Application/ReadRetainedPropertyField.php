<?php

namespace App\Modules\PimProperties\Application;

use App\Modules\PimProperties\Domain\RetainedPropertyPayload;
use App\Modules\PimProperties\Models\RetainedPropertyRow;

final class ReadRetainedPropertyField
{
    /**
     * @return array{value: scalar|null, source_table: string, disposition: string, installation: string, snapshot: string, row_position: int, field_position: int}|null
     */
    public function execute(string $retainedId, int $fieldPosition): ?array
    {
        $row = RetainedPropertyRow::query()->find($retainedId);
        if ($row === null || $fieldPosition < 1 || $fieldPosition > $row->source_table->width()) {
            return null;
        }

        return [
            'value' => RetainedPropertyPayload::field($row->payload, $fieldPosition),
            'source_table' => $row->source_table->value,
            'disposition' => $row->source_table->disposition(),
            'installation' => $row->installation,
            'snapshot' => $row->snapshot,
            'row_position' => $row->row_position,
            'field_position' => $fieldPosition,
        ];
    }
}
