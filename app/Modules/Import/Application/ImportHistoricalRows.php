<?php

namespace App\Modules\Import\Application;

use App\Foundation\Import\GuardedHistoricalRows;
use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Modules\Import\Domain\RowLayout;
use Closure;

final readonly class ImportHistoricalRows implements GuardedHistoricalRows, HistoricalRowDispositions, HistoricalSnapshotProgress
{
    public function __construct(private ImportRows $rows) {}

    public function execute(
        string $sourceSystem,
        string $table,
        string $snapshot,
        callable $readAfter,
        int $width,
        Closure $sourceKey,
        Closure $write,
        ?Closure $reject = null,
        ?Closure $rejectedKey = null,
        bool $trackRepeats = false,
        ?Closure $rejectNew = null,
        bool $recoverRejectedKeys = false,
        ?Closure $beforeRecord = null,
        bool $rejectMissingKey = false,
    ): int {
        return $this->rows->execute($sourceSystem, $table, $snapshot, $readAfter, new RowLayout($width, $sourceKey), $write, $reject, $rejectedKey, $trackRepeats, $rejectNew, $recoverRejectedKeys, $beforeRecord, $rejectMissingKey);
    }

    public function requireParentStreamReady(string $sourceSystem, string $table, string $snapshot, bool $sealIfAbsent = false): void
    {
        $this->rows->requireParentStreamReady($sourceSystem, $table, $snapshot, $sealIfAbsent);
    }

    public function recordDisposition(
        string $sourceSystem,
        string $table,
        string $snapshot,
        callable $readAfter,
        int $width,
        HistoricalRowRejection $disposition,
        ?Closure $beforeRecord = null,
        ?Closure $overrideDisposition = null,
    ): int {
        return $this->rows->execute($sourceSystem, $table, $snapshot, $readAfter, new RowLayout($width, null), $disposition, reject: $overrideDisposition, beforeRecord: $beforeRecord, rejectMissingKey: true);
    }

    public function hasConflict(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
    {
        return $this->rows->hasConflict($sourceSystem, $table, $snapshot, $sourceKey);
    }

    public function wasAcceptedInSnapshot(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
    {
        return $this->rows->wasAcceptedInSnapshot($sourceSystem, $table, $snapshot, $sourceKey);
    }

    public function committedProgress(string $sourceSystem, string $table, string $snapshot): array
    {
        return $this->rows->committedProgress($sourceSystem, $table, $snapshot);
    }
}
