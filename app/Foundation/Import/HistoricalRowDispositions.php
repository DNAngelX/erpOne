<?php

namespace App\Foundation\Import;

/** Reconcile a table with a fixed disposition and no target identity. */
interface HistoricalRowDispositions
{
    /**
     * Recognized rows receive the supplied reason. Malformed rows retain the unknown-shape reason.
     *
     * @param  callable(int): iterable<mixed>  $readAfter
     * @return int Committed position in this tenant's immutable stream.
     */
    public function recordDisposition(
        string $sourceSystem,
        string $table,
        string $snapshot,
        callable $readAfter,
        int $width,
        HistoricalRowRejection $disposition,
    ): int;
}
