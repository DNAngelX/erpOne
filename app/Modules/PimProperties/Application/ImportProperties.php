<?php

namespace App\Modules\PimProperties\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimProperties\Domain\PropertySourceTable;
use App\Modules\PimProperties\Domain\RetainedPropertyPayload;
use App\Modules\PimProperties\Models\RetainedPropertyRow;
use Generator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ImportProperties
{
    public function __construct(
        private HistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, list<string>>  $authorisedAssignments  Complete operator-approved tenant IDs per installation.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for the supplied streams of an immutable snapshot.
     * @return array<string, int> Committed positions by supplied table.
     */
    public function execute(string $installation, string $snapshot, array $authorisedAssignments, array $readers): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot identity are required.');
        }

        foreach ($readers as $table => $read) {
            if (! is_string($table) || PropertySourceTable::tryFrom($table) === null || ! is_callable($read)) {
                throw new InvalidArgumentException('Unexpected table or reader for property intake.');
            }
        }

        $assigned = array_values(array_unique($authorisedAssignments[$installation] ?? []));
        sort($assigned, SORT_STRING);
        $this->bindAssignment($tenantId, $installation, $snapshot, $assigned);

        $rejection = match (true) {
            $assigned === [] => HistoricalRowRejection::MissingAssignment,
            count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
            $assigned[0] !== $tenantId => HistoricalRowRejection::TenantMismatch,
            default => null,
        };

        $counts = [];
        foreach ($readers as $name => $read) {
            $table = PropertySourceTable::from($name);
            $counts[$name] = $rejection !== null
                ? $this->dispositions->recordDisposition($installation, $name, $snapshot, $read, $table->width(), $rejection)
                : $this->retain($installation, $snapshot, $table, $read);
        }

        return $counts;
    }

    /** @param list<string> $assigned */
    private function bindAssignment(string $tenantId, string $installation, string $snapshot, array $assigned): void
    {
        $key = [
            'tenant_id' => $tenantId,
            'source_hash' => hash('sha256', $installation),
            'snapshot_hash' => hash('sha256', $snapshot),
        ];
        $hash = hash('sha256', serialize($assigned));

        DB::transaction(function () use ($key, $hash): void {
            $bindings = DB::table('pim_property_snapshot_assignments');
            $bindings->insertOrIgnore([...$key, 'assignment_hash' => $hash]);
            if ($bindings->where($key)->lockForUpdate()->value('assignment_hash') !== $hash) {
                throw new InvalidArgumentException('The tenant assignment changed for this property snapshot. Use a new snapshot ID.');
            }
        }, attempts: 5);
    }

    /** @param callable(int): iterable<mixed> $read */
    private function retain(string $installation, string $snapshot, PropertySourceTable $table, callable $read): int
    {
        $position = 0;

        return $this->rows->execute(
            $installation,
            $table->value,
            $snapshot,
            static function (int $offset) use ($read, &$position): Generator {
                $position = $offset;
                foreach ($read($offset) as $row) {
                    $position++;
                    yield $row;
                }
            },
            $table->width(),
            static fn (array $row): string => hash('sha256', RetainedPropertyPayload::encode($row)),
            static function (string $key, array $row) use ($installation, $snapshot, $table, &$position): string {
                return RetainedPropertyRow::query()->create([
                    'source_table' => $table,
                    'installation' => $installation,
                    'snapshot' => $snapshot,
                    'row_position' => $position,
                    'payload' => RetainedPropertyPayload::encode($row),
                ])->getKey();
            },
            trackRepeats: true,
        );
    }
}
