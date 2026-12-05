<?php

namespace App\Modules\SettingsTenant\Application;

use App\Foundation\Import\GuardedHistoricalRows;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsTenant\Domain\IdentitySourceTable;
use App\Modules\SettingsTenant\Models\AccountingLocation;
use App\Modules\SettingsTenant\Models\Store;
use App\Modules\SettingsTenant\Models\Warehouse;
use InvalidArgumentException;

final readonly class ImportTenantSettings
{
    public function __construct(
        private GuardedHistoricalRows $rows,
        private TenantContext $tenant,
        private BindSnapshotAssignment $assignments,
    ) {}

    /**
     * @param  array<string, list<string>>  $authorisedAssignments  Complete operator-approved tenant IDs per installation, independent of the positional input.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Open each original table at a row offset, including on provenance recovery.
     * @return array<string, int> Committed row counts, including quarantined rows.
     */
    public function execute(string $installation, string $snapshot, array $authorisedAssignments, array $readers): array
    {
        $tenantId = $this->tenant->id();
        $tables = IdentitySourceTable::cases();
        if (trim($installation) === '' || strlen($installation) > 255 || ! mb_check_encoding($installation, 'UTF-8') || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('A snapshot must provide exactly the three tenant settings table readers.');
        }
        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }

        $assigned = array_values(array_unique($authorisedAssignments[$installation] ?? []));
        $assignmentRejection = match (true) {
            $assigned === [] => HistoricalRowRejection::MissingAssignment,
            count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
            $assigned[0] !== $tenantId => HistoricalRowRejection::TenantMismatch,
            default => null,
        };
        $checkPendingAssignment = $this->assignments->prepare($installation, $snapshot, $assigned, $assignmentRejection);

        $sourceHash = hash('sha256', $installation);
        $counts = [];
        foreach ($tables as $table) {
            $read = $readers[$table->value];
            $counts[$table->value] = $this->rows->execute(
                $installation,
                $table->value,
                $snapshot,
                function (int $offset) use ($read, $checkPendingAssignment): iterable {
                    $checkPendingAssignment?->__invoke();

                    return $read($offset);
                },
                $table->width(),
                $table->sourceKey(...),
                fn (string $key, array $row): string => $this->write($installation, $sourceHash, $table, $key, $row),
                fn (array $row): ?HistoricalRowRejection => $assignmentRejection ?? $this->validateFields($table, $row),
                rejectedKey: $table === IdentitySourceTable::Warehouse ? null : $table->keyFromPartialRow(...),
                trackRepeats: $table === IdentitySourceTable::Store,
                rejectNew: $table === IdentitySourceTable::AccountingLocation
                    ? fn (array $row): ?HistoricalRowRejection => $this->validateShop($installation, $sourceHash, $snapshot, $table->shopSourceId($row))
                    : null,
                recoverRejectedKeys: $table === IdentitySourceTable::AccountingLocation && $assignmentRejection === null,
                beforeRecord: $checkPendingAssignment,
            );
            $checkPendingAssignment?->__invoke();
        }

        return $counts;
    }

    /** @param list<scalar|null> $row */
    private function validateFields(IdentitySourceTable $table, array $row): ?HistoricalRowRejection
    {
        if (in_array(null, $table->fields($row), true) || json_encode($row) === false) {
            return HistoricalRowRejection::InvalidFields;
        }
        if ($table === IdentitySourceTable::AccountingLocation && $table->shopSourceId($row) === null) {
            return HistoricalRowRejection::UnresolvedShop;
        }

        return null;
    }

    private function validateShop(string $installation, string $sourceHash, string $snapshot, ?int $shopSourceId): ?HistoricalRowRejection
    {
        if ($shopSourceId === null || $this->storeId($sourceHash, $shopSourceId) === null) {
            return HistoricalRowRejection::UnresolvedShop;
        }
        if ($this->rows->hasConflict($installation, IdentitySourceTable::Store->value, $snapshot, (string) $shopSourceId)) {
            return HistoricalRowRejection::AmbiguousShop;
        }

        return $this->rows->wasAcceptedInSnapshot($installation, IdentitySourceTable::Store->value, $snapshot, (string) $shopSourceId)
            ? null
            : HistoricalRowRejection::UnresolvedShop;
    }

    /** @param list<scalar|null> $row */
    private function write(string $installation, string $sourceHash, IdentitySourceTable $table, string $key, array $row): string
    {
        $attributes = [
            'source_installation' => $installation,
            'source_hash' => $sourceHash,
            'source_id' => (int) $key,
            ...$table->fields($row),
        ];

        $target = match ($table) {
            IdentitySourceTable::Store => Store::query()->create([
                ...$attributes,
                'retained_positions' => $table->retainedPositions($row),
            ]),
            IdentitySourceTable::Warehouse => Warehouse::query()->create([
                ...$attributes,
                'retained_positions' => $table->retainedPositions($row),
            ]),
            IdentitySourceTable::AccountingLocation => AccountingLocation::query()->create([
                ...$attributes,
                'store_id' => $this->storeId($sourceHash, $table->shopSourceId($row)),
            ]),
        };

        return $target->getKey();
    }

    private function storeId(string $sourceHash, int $shopSourceId): ?string
    {
        return Store::query()->where('source_hash', $sourceHash)->where('source_id', $shopSourceId)->value('id');
    }
}
