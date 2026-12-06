<?php

namespace App\Modules\LegacySync\Application;

use App\Foundation\Import\GuardedHistoricalRows;
use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\LegacySync\Domain\ConfirmedLegacySyncMapping;
use App\Modules\LegacySync\Domain\LegacySyncRow;
use App\Modules\LegacySync\Domain\LegacySyncTable;
use App\Modules\LegacySync\Models\LegacySyncDefinition;
use App\Modules\LegacySync\Models\LegacySyncRetainedRow;
use App\Modules\LegacySync\Models\LegacySyncSnapshot;
use Closure;
use Generator;
use InvalidArgumentException;

final readonly class RestoreLegacySync
{
    private const INTAKE_COLUMNS = 3;

    public function __construct(
        private TenantContext $tenant,
        private GuardedHistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
    ) {}

    /**
     * @param  array<string, callable(int): iterable<LegacySyncRow>>  $readers  Reopen each immutable table at its committed offset.
     * @param  array<string, ConfirmedLegacySyncMapping>  $mappings  Reviewed projection rules keyed by source table.
     * @return array<string, int> Committed occurrences, including repeats and quarantine.
     */
    public function execute(
        string $sourceSystem,
        string $snapshot,
        ApprovedLegacySyncAssignments $assignments,
        array $readers,
        array $mappings = [],
    ): array {
        $tenantId = $this->tenant->id();
        if (trim($sourceSystem) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source system and immutable snapshot identity are required.');
        }

        $tables = LegacySyncTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('A legacy sync snapshot requires exactly nine table readers.');
        }
        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }

        $mappingHashes = [];
        foreach ($mappings as $name => $mapping) {
            if (! $mapping instanceof ConfirmedLegacySyncMapping || $mapping->table->value !== $name) {
                throw new InvalidArgumentException('Each confirmed mapping must be keyed by its source table.');
            }
            $mappingHashes[$name] = $mapping->snapshotHash();
        }
        ksort($mappingHashes, SORT_STRING);

        $intakeHash = hash('sha256', serialize([$assignments->snapshotHash(), $mappingHashes]));
        $binding = LegacySyncSnapshot::query()->createOrFirst([
            'source_hash' => hash('sha256', $sourceSystem),
            'snapshot_hash' => hash('sha256', $snapshot),
        ], ['intake_hash' => $intakeHash]);
        if ($binding->intake_hash !== $intakeHash) {
            throw new InvalidArgumentException('The legacy sync snapshot assignment or mappings changed. Use a new snapshot ID.');
        }

        $counts = [];
        foreach ($tables as $table) {
            $mapping = $mappings[$table->value] ?? null;
            $read = $this->prepareReader($readers[$table->value], $table, $assignments, $tenantId, $mapping?->projectionHash());
            $retain = $this->retain($binding, $table);
            $assignmentRejection = static function (array $row) use ($table): ?HistoricalRowRejection {
                $reason = $row[$table->width()];

                return $reason === null ? null : HistoricalRowRejection::from($reason);
            };

            $counts[$table->value] = $mapping === null
                ? $this->dispositions->recordDisposition(
                    $sourceSystem,
                    $table->value,
                    $snapshot,
                    $read,
                    $table->width() + self::INTAKE_COLUMNS,
                    match ($table) {
                        LegacySyncTable::Report, LegacySyncTable::ReportOption => HistoricalRowRejection::LegacySyncReportArchive,
                        LegacySyncTable::Schedule => HistoricalRowRejection::LegacySyncScheduleArchive,
                        default => HistoricalRowRejection::PendingLegacySyncMapping,
                    },
                    beforeRecord: $retain,
                    overrideDisposition: $assignmentRejection,
                )
                : $this->rows->execute(
                    $sourceSystem,
                    $table->value,
                    $snapshot,
                    $read,
                    $table->width() + self::INTAKE_COLUMNS,
                    $mapping->sourceKey(...),
                    static fn (string $key, array $row): string => LegacySyncDefinition::query()->create([
                        'source_hash' => $binding->source_hash,
                        'source_table' => $table->value,
                        'key_hash' => hash('sha256', $key),
                        'fields' => $mapping->fields($row),
                    ])->getKey(),
                    reject: $assignmentRejection,
                    trackRepeats: true,
                    rejectNew: static fn (array $row): ?HistoricalRowRejection => match (true) {
                        ! $mapping->allows($row) => HistoricalRowRejection::PendingLegacySyncMapping,
                        json_encode($mapping->fields($row)) === false => HistoricalRowRejection::InvalidFields,
                        default => null,
                    },
                    beforeRecord: $retain,
                    rejectMissingKey: true,
                );
        }

        return $counts;
    }

    /**
     * @param  callable(int): iterable<LegacySyncRow>  $read
     * @return Closure(int): Generator
     */
    private function prepareReader(
        callable $read,
        LegacySyncTable $table,
        ApprovedLegacySyncAssignments $assignments,
        string $tenantId,
        ?string $projectionHash,
    ): Closure {
        return static function (int $offset) use ($read, $table, $assignments, $tenantId, $projectionHash): Generator {
            foreach ($read($offset) as $row) {
                if (! $row instanceof LegacySyncRow || ! $table->recognizes($row->positions)) {
                    yield [];

                    continue;
                }

                // Core Import fingerprints the positional row together with its confirmed scope and projection.
                yield [
                    ...$row->positions,
                    $assignments->rejectionFor($row, $tenantId)?->value,
                    hash('sha256', serialize($row->subjects)),
                    $projectionHash,
                ];
            }
        };
    }

    /** @return Closure(bool, mixed, int): void */
    private function retain(LegacySyncSnapshot $binding, LegacySyncTable $table): Closure
    {
        return static function (bool $identified, array $row, int $position) use ($binding, $table): void {
            if ($row === [] || $row[$table->width()] !== null) {
                return;
            }

            LegacySyncRetainedRow::query()->create([
                'snapshot_id' => $binding->getKey(),
                'source_table' => $table->value,
                'position' => $position,
                'positional_payload' => serialize(array_slice($row, 0, $table->width())),
            ]);
        };
    }
}
