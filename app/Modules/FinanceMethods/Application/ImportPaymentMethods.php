<?php

namespace App\Modules\FinanceMethods\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\FinanceMethods\Domain\PaymentSourceTable;
use App\Modules\FinanceMethods\Models\PaymentIntake;
use App\Modules\FinanceMethods\Models\PaymentMethodRecord;
use Generator;
use InvalidArgumentException;

final readonly class ImportPaymentMethods
{
    public function __construct(private HistoricalRows $rows, private TenantContext $tenant) {}

    /**
     * @param  array<string, list<string>>  $approvedAssignments  Complete operator-approved tenants per source installation.
     * @param  array<string, callable(int): iterable<mixed>>  $readers  Immutable table streams opened after the committed offset.
     * @return array<string, int> Committed occurrences per table, including held rows.
     */
    public function execute(string $installation, string $snapshot, array $approvedAssignments, array $readers): array
    {
        $tenantId = $this->tenant->id();
        if (trim($installation) === '' || strlen($installation) > 255 || preg_match('//u', $installation) !== 1 || trim($snapshot) === '') {
            throw new InvalidArgumentException('A source installation and immutable snapshot are required.');
        }

        $tables = PaymentSourceTable::cases();
        if (count($readers) !== count($tables)) {
            throw new InvalidArgumentException('Provide exactly the nine payment table readers.');
        }
        foreach ($tables as $table) {
            if (! is_callable($readers[$table->value] ?? null)) {
                throw new InvalidArgumentException('Missing reader for '.$table->value.'.');
            }
        }

        $assigned = array_values(array_unique($approvedAssignments[$installation] ?? []));
        sort($assigned, SORT_STRING);
        $rejection = match (true) {
            $assigned === [] => HistoricalRowRejection::MissingAssignment,
            count($assigned) > 1 => HistoricalRowRejection::AmbiguousAssignment,
            $assigned[0] !== $tenantId => HistoricalRowRejection::TenantMismatch,
            default => null,
        };
        $sourceHash = hash('sha256', $installation);
        $snapshotHash = hash('sha256', $snapshot);
        $assignmentHash = hash('sha256', serialize($assigned));
        $intake = PaymentIntake::query()->firstOrCreate([
            'source_hash' => $sourceHash,
            'snapshot_hash' => $snapshotHash,
        ], ['assignment_hash' => $assignmentHash]);
        if ($intake->assignment_hash !== $assignmentHash) {
            throw new InvalidArgumentException('The payment snapshot assignment has changed. Reconcile under a new snapshot ID.');
        }

        $counts = [];
        foreach ($tables as $table) {
            $read = $readers[$table->value];
            $counts[$table->value] = $this->rows->execute(
                $installation, $table->value, $snapshot,
                static function (int $offset) use ($read, $table, $snapshotHash): Generator {
                    foreach ($read($offset) as $input) {
                        yield $table->prepare($input, $snapshotHash, ++$offset);
                    }
                },
                $table->width() + 1,
                static fn (array $row): string => $row[$table->width()],
                static function (string $key, array $row) use ($sourceHash, $installation, $table): string {
                    array_pop($row);
                    $historicalId = str_starts_with($key, 'historical:') ? substr($key, strlen('historical:')) : null;

                    return PaymentMethodRecord::query()->create([
                        'source_installation' => $installation,
                        'source_hash' => $sourceHash,
                        'source_table' => $table->value,
                        'source_key_hash' => hash('sha256', $key),
                        'historical_id' => $historicalId,
                        'disposition' => $table->disposition($historicalId),
                        'retained_positions' => json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                    ])->getKey();
                },
                reject: static fn (array $row): ?HistoricalRowRejection => $rejection ?? (json_encode($row) === false ? HistoricalRowRejection::InvalidFields : null),
                rejectedKey: static fn (mixed $prepared): ?string => is_string($prepared) ? $prepared : null,
                trackRepeats: true,
            );
        }

        return $counts;
    }
}
