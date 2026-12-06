<?php

namespace App\Foundation\Import;

use Closure;

/** Positional import with a guard for each newly committed occurrence. */
interface GuardedHistoricalRows extends HistoricalRows
{
    /**
     * @param  (Closure(bool, mixed, int): void)|null  $beforeRecord  Receives the key identification status, input row and one-based position under the checkpoint lock.
     * @param  bool  $rejectMissingKey  Also run the rejection callback for recognized rows without a usable key.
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
        ?Closure $beforeRecord = null,
        bool $rejectMissingKey = false,
    ): int;
}
