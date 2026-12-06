<?php

namespace App\Modules\ExchangeMonitoring\Application;

use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeMonitoring\Domain\MonitoringPayload;
use App\Modules\ExchangeMonitoring\Domain\MonitoringSourceTable;
use App\Modules\ExchangeMonitoring\Models\ArchivedMonitoringRow;
use Generator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ArchiveExchangeMonitoring
{
    public function __construct(
        private TenantContext $tenant,
        private HistoricalRows $rows,
        private HistoricalRowDispositions $dispositions,
    ) {}

    /**
     * @param  array<string, list<string>>  $approvedAssignments  Complete operator-approved tenant IDs per installation.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Reopenable readers for supplied tables in an immutable snapshot.
     * @return array<string, int> Committed occurrences by supplied table.
     */
    public function execute(string $installation, string $snapshot, array $approvedAssignments, array $readers): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || trim($snapshot) === '') {
            throw new InvalidArgumentException('Installation and immutable snapshot identities are required.');
        }

        foreach ($readers as $name => $read) {
            if (! is_string($name) || MonitoringSourceTable::tryFrom($name) === null || ! is_callable($read)) {
                throw new InvalidArgumentException('Unexpected table or reader for exchange monitoring intake.');
            }
        }

        $assigned = $approvedAssignments[$installation] ?? [];
        foreach ($assigned as $id) {
            if (! is_string($id) || trim($id) === '') {
                throw new InvalidArgumentException('Approved tenant IDs must be nonblank strings.');
            }
        }
        $assigned = array_values(array_unique($assigned));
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
            $table = MonitoringSourceTable::from($name);
            $counts[$name] = $rejection === null
                ? $this->archive($installation, $snapshot, $table, $read)
                : $this->dispositions->recordDisposition($installation, $name, $snapshot, $read, $table->width(), $rejection);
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
            $bindings = DB::table('exchange_monitoring_snapshot_assignments');
            $bindings->insertOrIgnore([...$key, 'assignment_hash' => $hash]);
            if ($bindings->where($key)->lockForUpdate()->value('assignment_hash') !== $hash) {
                throw new InvalidArgumentException('The exchange monitoring snapshot assignment changed. Use a new snapshot ID.');
            }
        }, attempts: 5);
    }

    /** @param callable(int): iterable<mixed> $read */
    private function archive(string $installation, string $snapshot, MonitoringSourceTable $table, callable $read): int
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
            static fn (array $row): string => hash('sha256', MonitoringPayload::encode($row)),
            static function (string $key, array $row) use ($installation, $snapshot, $table, &$position): string {
                return ArchivedMonitoringRow::query()->create([
                    'source_table' => $table->value,
                    'installation' => $installation,
                    'snapshot' => $snapshot,
                    'row_position' => $position,
                    'positional_payload' => MonitoringPayload::encode($row),
                ])->getKey();
            },
            trackRepeats: true,
        );
    }
}
