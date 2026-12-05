<?php

namespace App\Modules\SettingsTenant\Application;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Settings\AccountingLocationIdentity;
use App\Modules\SettingsTenant\Domain\IdentitySourceTable;
use App\Modules\SettingsTenant\Models\AccountingLocation;

final readonly class FindAccountingLocationIdentity implements AccountingLocationIdentity
{
    public function __construct(private HistoricalRows $rows) {}

    public function resolve(string $installation, string $snapshot, int $sourceId, bool $sealIfAbsent = false): ?string
    {
        $table = IdentitySourceTable::AccountingLocation->value;
        $this->rows->requireParentStreamReady($installation, $table, $snapshot, $sealIfAbsent);
        if ($this->rows->hasConflict($installation, $table, $snapshot, (string) $sourceId)) {
            return null;
        }

        return AccountingLocation::query()
            ->where('source_hash', hash('sha256', $installation))
            ->where('source_id', $sourceId)
            ->lockForUpdate()
            ->value('id');
    }

    public function sourceHash(string $targetId): ?string
    {
        return AccountingLocation::query()->whereKey($targetId)->value('source_hash');
    }
}
