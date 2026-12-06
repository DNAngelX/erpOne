<?php

namespace App\Modules\SettingsVat\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Modules\SettingsVat\Domain\VatSourceTable;
use App\Modules\SettingsVat\Models\VatSnapshotAssignment;
use InvalidArgumentException;

final readonly class BindVatSnapshotAssignment
{
    public function __construct(private HistoricalSnapshotProgress $progress) {}

    /**
     * Bind within the transaction that imports both VAT streams.
     *
     * @param  list<string>  $assigned  Distinct assigned tenant IDs for the installation.
     */
    public function execute(string $installation, string $snapshot, array $assigned, ?HistoricalRowRejection $rejection): void
    {
        sort($assigned, SORT_STRING);
        $hash = hash('sha256', serialize($assigned));
        $binding = VatSnapshotAssignment::query()->lockForUpdate()->firstOrCreate([
            'source_hash' => hash('sha256', $installation),
            'snapshot_hash' => hash('sha256', $snapshot),
        ], ['assignment_hash' => $hash]);

        if ($binding->assignment_hash !== $hash) {
            throw new InvalidArgumentException('The tenant assignment changed for this VAT snapshot. Reconcile the intake and use a new snapshot ID.');
        }
        if ($binding->wasRecentlyCreated) {
            $this->verifyLegacyProgress($installation, $snapshot, $rejection);
        }
    }

    private function verifyLegacyProgress(string $installation, string $snapshot, ?HistoricalRowRejection $rejection): void
    {
        $hasCheckpoint = false;
        $hasAssignmentEvidence = false;
        foreach (VatSourceTable::cases() as $table) {
            ['has_checkpoint' => $checkpointExists, 'position' => $position, 'outcomes' => $outcomes] =
                $this->progress->committedProgress($installation, $table->value, $snapshot);
            $hasCheckpoint = $hasCheckpoint || $checkpointExists;
            $untrackedReplays = $position > array_sum(array_column($outcomes, 'count'));
            $this->requireLegacyMatch(! $untrackedReplays || $rejection === null);
            $hasAssignmentEvidence = $hasAssignmentEvidence || $untrackedReplays;

            foreach ($outcomes as ['reason' => $reason]) {
                if ($reason === 'unknown_shape' || $reason === 'missing_key') {
                    continue;
                }

                $this->requireLegacyMatch(match ($reason) {
                    HistoricalRowRejection::MissingAssignment->value => $rejection === HistoricalRowRejection::MissingAssignment,
                    null, 'changed_row', HistoricalRowRejection::InvalidFields->value,
                    HistoricalRowRejection::UnresolvedCountry->value, HistoricalRowRejection::UnresolvedLocation->value => $rejection === null,
                    default => false,
                });
                $hasAssignmentEvidence = true;
            }
        }

        $this->requireLegacyMatch(! $hasCheckpoint || $hasAssignmentEvidence);
    }

    private function requireLegacyMatch(bool $matches): void
    {
        if (! $matches) {
            throw new InvalidArgumentException('The tenant assignment cannot be verified against committed VAT progress. Reconcile the intake and use a new snapshot ID.');
        }
    }
}
