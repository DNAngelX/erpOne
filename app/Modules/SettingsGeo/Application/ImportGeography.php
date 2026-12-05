<?php

namespace App\Modules\SettingsGeo\Application;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsGeo\Domain\GeoSourceTable;
use App\Modules\SettingsGeo\Domain\PositionalJson;
use App\Modules\SettingsGeo\Models\GeoImportRecord;
use InvalidArgumentException;

final readonly class ImportGeography
{
    public function __construct(private HistoricalRows $rows, private TenantContext $tenant) {}

    /**
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Open each original table at a row offset, including on provenance recovery.
     * @return array<string, int> Committed row counts, including rows deferred or quarantined.
     */
    public function execute(string $sourceSystem, string $snapshot, array $readers): array
    {
        $this->tenant->id();
        $tables = GeoSourceTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('A snapshot must provide exactly the seven geography table readers.');
        }

        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }

        $sourceHash = hash('sha256', $sourceSystem);
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table->value] = $this->rows->execute(
                $sourceSystem,
                $table->value,
                $snapshot,
                $readers[$table->value],
                $table->width(),
                $table->sourceKey(...),
                fn (string $key, array $row): int => $this->write($sourceSystem, $sourceHash, $table, $key, $row),
                rejectedKey: $table === GeoSourceTable::Country ? $table->keyFromPartialRow(...) : null,
                recoverRejectedKeys: $table === GeoSourceTable::Country,
            );
        }

        return $counts;
    }

    /** @param list<scalar|null> $row */
    private function write(string $sourceSystem, string $sourceHash, GeoSourceTable $table, string $key, array $row): int
    {
        $projection = $table->project($row);
        $countrySourceId = $table === GeoSourceTable::Country ? null : ($projection['country_source_id'] ?? null);
        $currencyCode = $table === GeoSourceTable::Currency ? null : ($projection['currency_code'] ?? null);
        $countryId = $this->parentId($sourceHash, GeoSourceTable::Country, $countrySourceId);
        $currencyId = $this->parentId($sourceHash, GeoSourceTable::Currency, $currencyCode);
        $disposition = match (true) {
            $table === GeoSourceTable::RegionalLanguage => 'staged',
            ($countrySourceId !== null && $countryId === null),
            ($currencyCode !== null && $currencyId === null) => 'unresolved_parent',
            $table === GeoSourceTable::CountryState => 'unverified_key',
            default => 'mapped',
        };

        return GeoImportRecord::query()->create([
            'source_system' => $sourceSystem,
            'source_hash' => $sourceHash,
            'source_table' => $table->value,
            'source_key' => $key,
            'disposition' => $disposition,
            'projection' => $projection,
            'retained_positions' => PositionalJson::encode((object) $table->retainedPositions($row)),
            'country_id' => $countryId,
            'currency_id' => $currencyId,
        ])->getKey();
    }

    private function parentId(string $sourceHash, GeoSourceTable $table, int|string|null $sourceId): ?int
    {
        if ($sourceId === null) {
            return null;
        }

        $record = GeoImportRecord::query()
            ->where('source_hash', $sourceHash)
            ->where('source_table', $table->value)
            ->where('source_key', GeoSourceTable::key($sourceId))
            ->where('disposition', 'mapped')
            ->first();

        return $record?->getKey();
    }
}
