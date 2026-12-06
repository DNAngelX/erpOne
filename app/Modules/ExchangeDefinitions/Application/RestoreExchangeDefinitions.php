<?php

namespace App\Modules\ExchangeDefinitions\Application;

use App\Foundation\Import\GuardedHistoricalRows;
use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeDefinitions\Domain\ConfirmedExchangeMapping;
use App\Modules\ExchangeDefinitions\Domain\ExchangeSourceTable;
use App\Modules\ExchangeDefinitions\Models\ExchangeDefinition;
use App\Modules\ExchangeDefinitions\Models\ExchangeRestoreSnapshot;
use App\Modules\ExchangeDefinitions\Models\ExchangeRetainedRow;
use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;

final readonly class RestoreExchangeDefinitions
{
    public function __construct(
        private TenantContext $tenant,
        private GuardedHistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
    ) {}

    /**
     * @param  array<string, list<string>>  $approvedAssignments  Complete operator-approved tenant IDs per installation.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopen each immutable table at its committed offset.
     * @param  array<string, ConfirmedExchangeMapping>  $mappings  Reviewed projection rules keyed by source table.
     * @return array<string, int> Committed occurrences, including repeats and quarantine.
     */
    public function execute(string $installation, string $snapshot, array $approvedAssignments, array $readers, array $mappings = []): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('Installation and immutable snapshot identities are required.');
        }

        $tables = ExchangeSourceTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('An exchange snapshot requires exactly six table readers.');
        }
        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }

        $mappingHashes = [];
        foreach ($mappings as $name => $mapping) {
            if (! $mapping instanceof ConfirmedExchangeMapping || $mapping->table->value !== $name) {
                throw new InvalidArgumentException('Each confirmed mapping must be keyed by its source table.');
            }
            if ($mapping->table->hasExportParent() && ! isset($mappings[ExchangeSourceTable::Export->value])) {
                throw new InvalidArgumentException('A confirmed child mapping requires a confirmed export mapping.');
            }
            $mappingHashes[$name] = $mapping->snapshotHash();
        }
        ksort($mappingHashes, SORT_STRING);

        $assigned = $approvedAssignments[$installation] ?? [];
        foreach ($assigned as $id) {
            if (! is_string($id) || trim($id) === '') {
                throw new InvalidArgumentException('Approved tenant IDs must be nonblank strings.');
            }
        }
        $assigned = array_values(array_unique($assigned));
        sort($assigned, SORT_STRING);
        $rejection = match (true) {
            $assigned === [] => HistoricalRowRejection::MissingAssignment,
            count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
            $assigned[0] !== $tenantId => HistoricalRowRejection::TenantMismatch,
            default => null,
        };

        $intakeHash = hash('sha256', serialize([$assigned, $mappingHashes]));
        $binding = ExchangeRestoreSnapshot::query()->createOrFirst([
            'source_hash' => hash('sha256', $installation),
            'snapshot_hash' => hash('sha256', $snapshot),
        ], ['intake_hash' => $intakeHash]);
        if ($binding->intake_hash !== $intakeHash) {
            throw new InvalidArgumentException('The exchange snapshot assignment or mappings changed. Use a new snapshot ID.');
        }

        $counts = [];
        foreach ($tables as $table) {
            $read = $readers[$table->value];
            $mapping = $mappings[$table->value] ?? null;
            $disposition = $rejection ?? match (true) {
                $table === ExchangeSourceTable::ApiFilter => HistoricalRowRejection::InactiveApiFilter,
                $mapping === null => HistoricalRowRejection::PendingExchangeMapping,
                default => null,
            };

            $counts[$table->value] = $disposition === null
                ? $this->project(
                    $installation,
                    $snapshot,
                    $binding,
                    $read,
                    $mapping,
                    $table->hasExportParent() ? $mappings[ExchangeSourceTable::Export->value] : null,
                )
                : $this->dispositions->recordDisposition(
                    $installation,
                    $table->value,
                    $snapshot,
                    $read,
                    $table->width(),
                    $disposition,
                    $rejection === null ? $this->retain($binding, $table) : null,
                );
        }

        return $counts;
    }

    /** @param callable(int): iterable<mixed> $read */
    private function project(
        string $installation,
        string $snapshot,
        ExchangeRestoreSnapshot $binding,
        callable $read,
        ConfirmedExchangeMapping $mapping,
        ?ConfirmedExchangeMapping $parentMapping,
    ): int {
        $table = $mapping->table;
        $signature = $mapping->projectionHash();
        $sourceHash = $binding->source_hash;

        return $this->rows->execute(
            $installation,
            $table->value,
            $snapshot,
            static function (int $offset) use ($read, $table, $signature): Generator {
                foreach ($read($offset) as $row) {
                    $recognized = $table->recognizedRow($row);
                    yield $recognized === null ? [$row] : [...$recognized, $signature];
                }
            },
            $table->width() + 1,
            $mapping->sourceKey(...),
            function (string $key, array $row) use ($mapping, $sourceHash, $table): string {
                $parentId = $table->hasExportParent()
                    ? ($this->exportId($sourceHash, $mapping->parentKey($row)) ?? throw new LogicException('Verified export parent disappeared.'))
                    : null;

                return ExchangeDefinition::query()->create([
                    'source_hash' => $sourceHash,
                    'source_table' => $table->value,
                    'key_hash' => hash('sha256', $key),
                    'parent_id' => $parentId,
                    'fields' => $mapping->fields($row),
                ])->getKey();
            },
            rejectedKey: static fn (mixed $row): ?string => $mapping->sourceKey(count($row) === 1 ? $row[0] : $row),
            trackRepeats: true,
            rejectNew: function (array $row) use ($mapping, $parentMapping, $installation, $snapshot, $sourceHash): ?HistoricalRowRejection {
                if (! $mapping->allows($mapping->sourceKey($row))) {
                    return HistoricalRowRejection::PendingExchangeMapping;
                }
                if (json_encode($mapping->fields($row)) === false) {
                    return HistoricalRowRejection::InvalidFields;
                }

                return $parentMapping !== null
                    ? $this->checkParent($installation, $snapshot, $sourceHash, $mapping->parentKey($row), $parentMapping)
                    : null;
            },
            recoverRejectedKeys: $table === ExchangeSourceTable::Export,
            beforeRecord: $this->retain($binding, $table, projected: true),
        );
    }

    /** @return Closure(bool, mixed, int): void */
    private function retain(ExchangeRestoreSnapshot $binding, ExchangeSourceTable $table, bool $projected = false): Closure
    {
        return static function (bool $identified, mixed $row, int $position) use ($binding, $table, $projected): void {
            if ($projected) {
                $row = count($row) === 1 ? null : array_slice($row, 0, $table->width());
            }
            if ($table->recognizedRow($row) === null) {
                return;
            }

            ExchangeRetainedRow::query()->create([
                'snapshot_id' => $binding->getKey(),
                'source_table' => $table->value,
                'position' => $position,
                'positional_payload' => serialize($row),
            ]);
        };
    }

    private function checkParent(string $installation, string $snapshot, string $sourceHash, ?string $key, ConfirmedExchangeMapping $parentMapping): ?HistoricalRowRejection
    {
        $parent = ExchangeSourceTable::Export->value;
        $this->rows->requireParentStreamReady($installation, $parent, $snapshot);

        return $key !== null
            && $parentMapping->allows($key)
            && $this->rows->wasAcceptedInSnapshot($installation, $parent, $snapshot, $key)
            && ! $this->rows->hasConflict($installation, $parent, $snapshot, $key)
            && $this->exportId($sourceHash, $key) !== null
                ? null
                : HistoricalRowRejection::UnverifiedExportParent;
    }

    private function exportId(string $sourceHash, ?string $key): ?string
    {
        if ($key === null) {
            return null;
        }

        return ExchangeDefinition::query()->where([
            'source_hash' => $sourceHash,
            'source_table' => ExchangeSourceTable::Export->value,
            'key_hash' => hash('sha256', $key),
        ])->value('id');
    }
}
