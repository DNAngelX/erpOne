<?php

namespace App\Foundation\Import;

use Closure;

/** Tenant-bound persistence contract for a single positional table in an immutable snapshot. */
interface HistoricalRows
{
    /**
     * @param  callable(int): iterable<mixed>  $readAfter
     * @param  Closure(list<scalar|null>): ?string  $sourceKey
     * @param  Closure(string, list<scalar|null>): (string|int)  $write  Runs within the checkpoint transaction.
     * @param  (Closure(list<scalar|null>): ?HistoricalRowRejection)|null  $reject  Checks identified rows within the checkpoint transaction.
     * @param  (Closure(mixed): ?string)|null  $rejectedKey  Extracts a trustworthy key for provenance only.
     * @param  (Closure(list<scalar|null>): ?HistoricalRowRejection)|null  $rejectNew  Checks only new target writes.
     * @param  bool  $recoverRejectedKeys  Reopen the original snapshot to check legacy shape and key rejections.
     */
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
    ): int;

    /** @throws IncompleteRejectedKeyProvenance */
    public function requireParentStreamReady(string $sourceSystem, string $table, string $snapshot, bool $sealIfAbsent = false): void;

    /** Determine whether a canonical source key had a conflicting or rejected occurrence in this snapshot. */
    public function hasConflict(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool;

    /** Determine whether a canonical source key was accepted or replayed in the supplied snapshot. */
    public function wasAcceptedInSnapshot(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool;
}
