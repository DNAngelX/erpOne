<?php

namespace App\Foundation\Import;

use Closure;

/** Positional import with a guard for each newly committed occurrence. */
interface GuardedHistoricalRows extends HistoricalRows
{
    /**
     * @param  (Closure(bool): void)|null  $beforeRecord  Runs under the checkpoint lock before recording any new row. The argument indicates whether the layout identified a key.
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
    ): int;
}
