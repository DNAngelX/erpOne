<?php

namespace App\Modules\SettingsUnits\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsUnits\Domain\UnitSourceTable;
use App\Modules\SettingsUnits\Models\Unit;
use App\Modules\SettingsUnits\Models\UnitCombination;
use App\Modules\SettingsUnits\Models\UnitName;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final readonly class ImportUnits
{
    public function __construct(private HistoricalRows $rows, private TenantContext $tenant) {}

    /**
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for an immutable snapshot.
     * @return array<string, int> Committed positions, including replays and quarantines.
     */
    public function execute(string $installation, string $snapshot, array $readers): array
    {
        $this->tenant->id();
        if (trim($installation) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        $tables = UnitSourceTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('A snapshot must provide exactly the three unit table readers.');
        }
        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }

        $sourceHash = hash('sha256', $installation);
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table->value] = $this->rows->execute(
                $installation,
                $table->value,
                $snapshot,
                $readers[$table->value],
                $table->width(),
                $table->sourceKey(...),
                fn (string $key, array $row): string => $this->write($table, $sourceHash, $key, $row),
                rejectedKey: $table->sourceKey(...),
                trackRepeats: true,
                rejectNew: fn (array $row): ?HistoricalRowRejection => $this->validate($table, $installation, $sourceHash, $snapshot, $row),
                recoverRejectedKeys: $table === UnitSourceTable::Unit,
            );
        }

        return $counts;
    }

    /** @param list<scalar|null> $row */
    private function validate(UnitSourceTable $table, string $installation, string $sourceHash, string $snapshot, array $row): ?HistoricalRowRejection
    {
        if (! $table->hasValidFields($row)) {
            return HistoricalRowRejection::InvalidFields;
        }
        if ($table === UnitSourceTable::Unit) {
            return null;
        }

        $parentTable = UnitSourceTable::Unit->value;
        $this->rows->requireParentStreamReady($installation, $parentTable, $snapshot);
        $parentId = $this->parentSourceId($table, $row);
        if ($this->rows->hasConflict($installation, $parentTable, $snapshot, $parentId)
            || $this->unit($sourceHash, $parentId)->lockForUpdate()->first(['id']) === null) {
            return HistoricalRowRejection::UnresolvedUnit;
        }

        return null;
    }

    /** @param list<scalar|null> $row */
    private function write(UnitSourceTable $table, string $sourceHash, string $key, array $row): string
    {
        if ($table === UnitSourceTable::Unit) {
            return Unit::query()->create([
                'source_hash' => $sourceHash,
                'source_id' => $key,
                'iso_code' => $row[2],
                'retained_positions' => $table->retainedPositions($row),
            ])->getKey();
        }

        $parent = $this->unit($sourceHash, $this->parentSourceId($table, $row))->lockForUpdate()->firstOrFail(['id']);
        $attributes = ['source_hash' => $sourceHash, 'unit_id' => $parent->getKey()];

        return match ($table) {
            UnitSourceTable::Name => UnitName::query()->create([...$attributes, 'language' => $row[1], 'name' => $row[2]])->getKey(),
            UnitSourceTable::Combination => UnitCombination::query()->create([
                ...$attributes,
                'content' => (string) $row[2],
                'retained_positions' => $table->retainedPositions($row),
            ])->getKey(),
        };
    }

    /** @param list<scalar|null> $row */
    private function parentSourceId(UnitSourceTable $table, array $row): string
    {
        return UnitSourceTable::sourceId($row[$table === UnitSourceTable::Name ? 0 : 1]);
    }

    /** @return Builder<Unit> */
    private function unit(string $sourceHash, string $sourceId): Builder
    {
        return Unit::query()->where('source_hash', $sourceHash)->where('source_id', $sourceId);
    }
}
