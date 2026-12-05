<?php

namespace App\Modules\SettingsGeo\Application;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Settings\CountryIdentity;
use App\Modules\SettingsGeo\Domain\GeoSourceTable;
use App\Modules\SettingsGeo\Models\GeoImportRecord;

final readonly class FindCountryIdentity implements CountryIdentity
{
    public function __construct(private HistoricalRows $rows) {}

    public function resolve(string $installation, string $snapshot, int $sourceId, bool $sealIfAbsent = false): ?int
    {
        $table = GeoSourceTable::Country->value;
        $key = GeoSourceTable::key($sourceId);
        $this->rows->requireParentStreamReady($installation, $table, $snapshot, $sealIfAbsent);
        if ($this->rows->hasConflict($installation, $table, $snapshot, $key)) {
            return null;
        }

        return GeoImportRecord::query()
            ->where('source_hash', hash('sha256', $installation))
            ->where('source_table', $table)
            ->where('source_key', $key)
            ->where('disposition', 'mapped')
            ->lockForUpdate()
            ->value('id');
    }
}
