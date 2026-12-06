<?php

namespace App\Foundation\Import;

use Closure;

/** Reconcile a table with a fixed disposition and no target identity. */
interface HistoricalRowDispositions
{
    /**
     * Recognized rows receive the supplied reason or its per-row override. Malformed rows retain the unknown-shape reason.
     *
     * @param  callable(int): iterable<mixed>  $readAfter
     * @param  (Closure(bool, mixed, int): void)|null  $beforeRecord  Receives the key identification status, input row and one-based position under the checkpoint lock.
     * @param  (Closure(list<scalar|null>): ?HistoricalRowRejection)|null  $overrideDisposition
     * @return int Committed position in this tenant's immutable stream.
     */
    public function recordDisposition(
        string $sourceSystem,
        string $table,
        string $snapshot,
        callable $readAfter,
        int $width,
        HistoricalRowRejection $disposition,
        ?Closure $beforeRecord = null,
        ?Closure $overrideDisposition = null,
    ): int;
}
