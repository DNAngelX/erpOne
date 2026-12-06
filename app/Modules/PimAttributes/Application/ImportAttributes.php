<?php

namespace App\Modules\PimAttributes\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Import\IncompleteRejectedKeyProvenance;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimAttributes\Domain\AttributeSourceTable;
use App\Modules\PimAttributes\Models\AttributeDefinition;
use App\Modules\PimAttributes\Models\AttributeTranslation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ImportAttributes
{
    public function __construct(
        private HistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
        private HistoricalSnapshotProgress $progress,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, list<string>>  $authorisedAssignments  Complete operator-approved tenant IDs per installation, independent of positional input.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for an immutable snapshot, with an optional translation stream.
     * @return array<string, int> Committed positions by supplied table.
     */
    public function execute(string $installation, string $snapshot, array $authorisedAssignments, array $readers): array
    {
        return $this->import($installation, $snapshot, $authorisedAssignments, $readers, AttributeSourceTable::cases(), [
            AttributeSourceTable::Definition,
            AttributeSourceTable::Variation,
            AttributeSourceTable::ItemValue,
        ]);
    }

    /**
     * @param  array<string, list<string>>  $authorisedAssignments  Complete operator-approved tenant IDs per installation.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for the supplied option streams.
     * @param  bool  $definitionStreamAbsent  Confirm that the immutable snapshot contains no definition rows.
     * @return array<string, int> Committed positions by supplied table.
     */
    public function executeOptions(string $installation, string $snapshot, array $authorisedAssignments, array $readers, bool $definitionStreamAbsent = false): array
    {
        return $this->import($installation, $snapshot, $authorisedAssignments, $readers, [
            AttributeSourceTable::Translation,
            ...AttributeOptionSourceTable::cases(),
        ], [], $definitionStreamAbsent);
    }

    /**
     * @param  array<string, list<string>>  $authorisedAssignments
     * @param  array<string, callable(int): iterable<mixed>>  $readers
     * @param  list<AttributeSourceTable|AttributeOptionSourceTable>  $tables
     * @param  list<AttributeSourceTable>  $required
     * @return array<string, int>
     */
    private function import(string $installation, string $snapshot, array $authorisedAssignments, array $readers, array $tables, array $required, bool $definitionStreamAbsent = false): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        if (array_diff(array_keys($readers), array_column($tables, 'value')) !== []) {
            throw new InvalidArgumentException('Unexpected table reader for attribute intake.');
        }
        foreach ($required as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('A reader is required for '.$table->value.'.');
            }
        }
        foreach ($readers as $table => $read) {
            if (! is_callable($read)) {
                throw new InvalidArgumentException('A reader is required for '.$table.'.');
            }
        }

        $assigned = array_values(array_unique($authorisedAssignments[$installation] ?? []));
        sort($assigned, SORT_STRING);
        $sourceHash = hash('sha256', $installation);
        $this->bindAssignment($tenantId, $sourceHash, $snapshot, $assigned);

        $assignmentRejection = match (true) {
            $assigned === [] => HistoricalRowRejection::MissingAssignment,
            count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
            $assigned[0] !== $tenantId => HistoricalRowRejection::TenantMismatch,
            default => null,
        };

        $counts = [];
        foreach ($tables as $table) {
            $read = $readers[$table->value] ?? null;
            if ($read === null) {
                continue;
            }

            if ($table === AttributeSourceTable::Translation && $assignmentRejection === null
                && ! isset($readers[AttributeSourceTable::Definition->value])) {
                $this->requireOptionTranslationParent($installation, $snapshot, $definitionStreamAbsent);
            }

            $retained = match (true) {
                $table instanceof AttributeOptionSourceTable => $table->retainedDisposition(),
                $table->isArchiveOnly() => HistoricalRowRejection::SourceOnlyUnresolved,
                default => null,
            };
            $counts[$table->value] = $retained !== null
                ? $this->dispositions->recordDisposition($installation, $table->value, $snapshot, $read, $table->width(), $assignmentRejection ?? $retained)
                : $this->rows->execute(
                    $installation,
                    $table->value,
                    $snapshot,
                    $read,
                    $table->width(),
                    $table->sourceKey(...),
                    fn (string $key, array $row): string => $this->write($table, $sourceHash, $key, $row),
                    reject: $assignmentRejection === null ? null : fn (): HistoricalRowRejection => $assignmentRejection,
                    rejectedKey: $table->sourceKey(...),
                    trackRepeats: true,
                    rejectNew: fn (array $row): ?HistoricalRowRejection => $this->validate($table, $installation, $sourceHash, $snapshot, $row),
                    recoverRejectedKeys: $table === AttributeSourceTable::Definition && $assignmentRejection === null,
                );
        }

        return $counts;
    }

    private function requireOptionTranslationParent(string $installation, string $snapshot, bool $definitionStreamAbsent): void
    {
        $parent = AttributeSourceTable::Definition->value;
        if (! $definitionStreamAbsent && ! $this->progress->committedProgress($installation, $parent, $snapshot)['has_checkpoint']) {
            throw new IncompleteRejectedKeyProvenance($parent);
        }

        DB::transaction(
            fn () => $this->rows->requireParentStreamReady($installation, $parent, $snapshot, sealIfAbsent: $definitionStreamAbsent),
            attempts: 5,
        );
    }

    /** @param list<string> $assigned */
    private function bindAssignment(string $tenantId, string $sourceHash, string $snapshot, array $assigned): void
    {
        $key = [
            'tenant_id' => $tenantId,
            'source_hash' => $sourceHash,
            'snapshot_hash' => hash('sha256', $snapshot),
        ];
        $hash = hash('sha256', serialize($assigned));

        DB::transaction(function () use ($key, $hash): void {
            $bindings = DB::table('pim_attribute_snapshot_assignments');
            $bindings->insertOrIgnore([...$key, 'assignment_hash' => $hash]);
            if ($bindings->where($key)->lockForUpdate()->value('assignment_hash') !== $hash) {
                throw new InvalidArgumentException('The tenant assignment changed for this attribute snapshot. Use a new snapshot ID.');
            }
        }, attempts: 5);
    }

    /** @param list<scalar|null> $row */
    private function validate(AttributeSourceTable $table, string $installation, string $sourceHash, string $snapshot, array $row): ?HistoricalRowRejection
    {
        if (! $table->hasValidFields($row)) {
            return HistoricalRowRejection::InvalidFields;
        }
        if ($table === AttributeSourceTable::Definition) {
            return null;
        }

        $parent = AttributeSourceTable::Definition->value;
        $id = AttributeSourceTable::sourceId($row[0]);
        $this->rows->requireParentStreamReady($installation, $parent, $snapshot);

        if ($this->rows->hasConflict($installation, $parent, $snapshot, $id)
            || $this->definition($sourceHash, $id)->lockForUpdate()->first(['id']) === null) {
            return HistoricalRowRejection::UnresolvedAttribute;
        }

        return null;
    }

    /** @param list<scalar|null> $row */
    private function write(AttributeSourceTable $table, string $sourceHash, string $key, array $row): string
    {
        if ($table === AttributeSourceTable::Definition) {
            return AttributeDefinition::query()->create([
                'source_hash' => $sourceHash,
                'source_id' => $key,
                ...AttributeSourceTable::definitionFields($row),
                'retained_positions' => AttributeSourceTable::retainedPositions($row),
            ])->getKey();
        }

        $definition = $this->definition($sourceHash, AttributeSourceTable::sourceId($row[0]))->lockForUpdate()->firstOrFail(['id']);

        return AttributeTranslation::query()->create([
            'source_hash' => $sourceHash,
            'attribute_id' => $definition->getKey(),
            'language' => $row[1],
            'name' => $row[2],
        ])->getKey();
    }

    /** @return Builder<AttributeDefinition> */
    private function definition(string $sourceHash, string $key): Builder
    {
        return AttributeDefinition::query()->where('source_hash', $sourceHash)->where('source_id', $key);
    }
}
