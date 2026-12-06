<?php

namespace App\Modules\SettingsVat\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Import\IncompleteRejectedKeyProvenance;
use App\Foundation\Settings\AccountingLocationIdentity;
use App\Foundation\Settings\CountryIdentity;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsVat\Domain\ProviderVatEvidence;
use App\Modules\SettingsVat\Domain\VatSourceTable;
use App\Modules\SettingsVat\Models\PostingAccount;
use App\Modules\SettingsVat\Models\VatConfiguration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ImportVatSettings
{
    public function __construct(
        private HistoricalRows $rows,
        private TenantContext $tenant,
        private CountryIdentity $countries,
        private AccountingLocationIdentity $locations,
        private BindVatSnapshotAssignment $assignments,
    ) {}

    /**
     * @param  array<string, list<string>>  $authorisedAssignments  Complete operator-approved assignments, independent of both inputs.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for both immutable source tables.
     * @param  list<array<string, mixed>>  $providerEntries  Explicit date-level projections for this installation and snapshot.
     * @return array<string, int> Committed row counts, including replays and quarantines.
     *
     * @throws IncompleteRejectedKeyProvenance When a required parent snapshot needs replay before a new link can be evaluated.
     * @throws InvalidArgumentException When snapshot inputs are invalid or the assignment disagrees with committed intake.
     */
    public function execute(string $installation, string $snapshot, array $authorisedAssignments, array $readers, array $providerEntries): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || strlen($installation) > 255 || ! mb_check_encoding($installation, 'UTF-8') || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        $tables = VatSourceTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('A snapshot must provide exactly the two VAT settings table readers.');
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
        $provider = new ProviderVatEvidence($providerEntries);

        return DB::transaction(function () use ($installation, $snapshot, $tables, $readers, $assigned, $assignmentRejection, $provider): array {
            $this->assignments->execute($installation, $snapshot, $assigned, $assignmentRejection);

            $counts = [];
            foreach ($tables as $table) {
                $counts[$table->value] = $this->importTable(
                    $installation, $snapshot, $table, $readers[$table->value], $assignmentRejection, $provider,
                );
            }

            return $counts;
        }, attempts: 5);
    }

    private function importTable(
        string $installation,
        string $snapshot,
        VatSourceTable $table,
        callable $reader,
        ?HistoricalRowRejection $assignmentRejection,
        ProviderVatEvidence $provider,
    ): int {
        $isVat = $table === VatSourceTable::Configuration;
        $model = $isVat ? VatConfiguration::class : PostingAccount::class;
        $sourceHash = hash('sha256', $installation);
        $read = function (int $offset) use ($installation, $snapshot, $table, $reader, $isVat, $provider, $assignmentRejection, $model, $sourceHash): iterable {
            foreach ($reader($offset) as $row) {
                $key = $assignmentRejection === null ? $table->sourceKey($row) : null;
                if ($isVat && is_array($row) && array_is_list($row)) {
                    // Append an internal fingerprint cell only after checking the original layout.
                    $width = count($row);
                    $row[$width] = $width === $table->width()
                        ? json_encode($provider->forConfiguration($table->fields($row)), JSON_THROW_ON_ERROR)
                        : null;
                }
                yield $row;

                // Core has recorded the occurrence before asking for the next row.
                if ($key !== null && $this->rows->hasConflict($installation, $table->value, $snapshot, $key)) {
                    $model::query()->where('source_hash', $sourceHash)->where('source_id', $key)
                        ->where('disputed', false)->update(['disputed' => true]);
                }
            }
        };

        return $this->rows->execute(
            $installation,
            $table->value,
            $snapshot,
            $read,
            $table->width() + (int) $isVat,
            $table->sourceKey(...),
            fn (string $key, array $row): string => $this->write($installation, $sourceHash, $snapshot, $table, $row),
            fn (array $row): ?HistoricalRowRejection => $assignmentRejection ?? $this->validateFields($table, $row),
            $table->sourceKey(...),
            trackRepeats: true,
            rejectNew: fn (array $row): ?HistoricalRowRejection => $this->validateParents($installation, $snapshot, $table, $row),
        );
    }

    private function validateFields(VatSourceTable $table, array $row): ?HistoricalRowRejection
    {
        return in_array(null, $table->fields($row), true) || json_encode($row) === false
            ? HistoricalRowRejection::InvalidFields
            : null;
    }

    private function validateParents(string $installation, string $snapshot, VatSourceTable $table, array $row): ?HistoricalRowRejection
    {
        $fields = $table->fields($row);
        $locationId = $this->locations->resolve($installation, $snapshot, $fields['location_source_id']);
        $requiresCountry = $table === VatSourceTable::Configuration;
        $countryId = $requiresCountry ? $this->countries->resolve($installation, $snapshot, $fields['country_source_id']) : null;
        if ($locationId === null) {
            return HistoricalRowRejection::UnresolvedLocation;
        }
        if ($requiresCountry && $countryId === null) {
            return HistoricalRowRejection::UnresolvedCountry;
        }

        return null;
    }

    private function write(string $installation, string $sourceHash, string $snapshot, VatSourceTable $table, array $row): string
    {
        $fields = $table->fields($row);
        $attributes = [
            'source_installation' => $installation,
            'source_hash' => $sourceHash,
            ...$fields,
            'location_id' => $this->locations->resolve($installation, $snapshot, $fields['location_source_id'], sealIfAbsent: true),
            'retained_positions' => $table->retainedPositions($row),
        ];
        if ($table === VatSourceTable::PostingAccount) {
            return PostingAccount::query()->create($attributes)->getKey();
        }

        $evidence = json_decode($row[$table->width()], true, flags: JSON_THROW_ON_ERROR);

        return VatConfiguration::query()->create([
            ...$attributes,
            'country_id' => $this->countries->resolve($installation, $snapshot, $fields['country_source_id'], sealIfAbsent: true),
            'evidence_status' => $evidence['status'],
            'started_at' => $evidence['started_at'] ?? null,
            'invalid_from' => $evidence['invalid_from'] ?? null,
            'rates' => $evidence['rates'] ?? null,
        ])->getKey();
    }
}
