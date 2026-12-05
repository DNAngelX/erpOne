<?php

namespace App\Modules\SettingsTenant\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Modules\SettingsTenant\Domain\IdentitySourceTable;
use App\Modules\SettingsTenant\Models\SettingsSnapshotAssignment;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class BindSnapshotAssignment
{
    public function __construct(private HistoricalSnapshotProgress $progress) {}

    /**
     * @param  list<string>  $assigned  Distinct tenant IDs for the installation.
     * @return (Closure(?bool=): void)|null Checks for a conflicting binding. Pass the row's identification status inside the checkpoint transaction to lock the snapshot and bind it for an identified row.
     */
    public function prepare(string $installation, string $snapshot, array $assigned, ?HistoricalRowRejection $rejection): ?Closure
    {
        sort($assigned, SORT_STRING);
        $hash = hash('sha256', serialize($assigned));
        $snapshotKey = [
            'source_hash' => hash('sha256', $installation),
            'snapshot_hash' => hash('sha256', $snapshot),
        ];

        return DB::transaction(function () use ($installation, $snapshot, $snapshotKey, $hash, $rejection): ?Closure {
            $storedHash = $this->storedHash($snapshotKey);
            if ($storedHash !== null) {
                $this->requireSameAssignment($storedHash, $hash);

                return null;
            }

            $hasAssignmentEvidence = $this->verifyLegacyProgress($installation, $snapshot, $rejection);
            if ($rejection !== null && ! $hasAssignmentEvidence) {
                return function (?bool $identified = null) use ($snapshotKey, $hash): void {
                    if ($identified !== null) {
                        $this->lockAssignment($snapshotKey, $hash, $identified);
                    } elseif (($storedHash = $this->storedHash($snapshotKey)) !== null) {
                        $this->requireSameAssignment($storedHash, $hash);
                    }
                };
            }

            $this->lockAssignment($snapshotKey, $hash, bind: true);

            return null;
        }, attempts: 5);
    }

    /** @param array{source_hash: string, snapshot_hash: string} $snapshotKey */
    private function storedHash(array $snapshotKey): ?string
    {
        return SettingsSnapshotAssignment::query()->where($snapshotKey)->value('assignment_hash');
    }

    /** @param array{source_hash: string, snapshot_hash: string} $snapshotKey */
    private function lockAssignment(array $snapshotKey, string $hash, bool $bind): void
    {
        $bindings = SettingsSnapshotAssignment::query();
        $snapshot = (clone $bindings)->where($snapshotKey);
        $assignment = $snapshot->exists()
            ? $snapshot->lockForUpdate()->firstOrFail()
            : $bindings->lockForUpdate()->createOrFirst($snapshotKey, ['assignment_hash' => $bind ? $hash : null]);

        if ($assignment->assignment_hash !== null) {
            $this->requireSameAssignment($assignment->assignment_hash, $hash);
        } elseif ($bind) {
            $assignment->update(['assignment_hash' => $hash]);
        }
    }

    private function requireSameAssignment(string $storedHash, string $hash): void
    {
        if ($storedHash !== $hash) {
            throw new InvalidArgumentException('The tenant assignment changed for this settings snapshot. Reconcile the intake and use a new snapshot ID.');
        }
    }

    private function verifyLegacyProgress(string $installation, string $snapshot, ?HistoricalRowRejection $rejection): bool
    {
        $hasAssignmentEvidence = false;
        foreach (IdentitySourceTable::cases() as $table) {
            ['position' => $position, 'outcomes' => $outcomes] = $this->progress->committedProgress($installation, $table->value, $snapshot);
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
                    HistoricalRowRejection::UnresolvedShop->value, HistoricalRowRejection::AmbiguousShop->value => $rejection === null,
                    default => false,
                });
                $hasAssignmentEvidence = true;
            }
        }

        return $hasAssignmentEvidence;
    }

    private function requireLegacyMatch(bool $matches): void
    {
        if (! $matches) {
            throw new InvalidArgumentException('The tenant assignment cannot be verified against committed settings rows. Reconcile the intake and use a new snapshot ID.');
        }
    }
}
