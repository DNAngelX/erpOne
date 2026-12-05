<?php

namespace App\Foundation\Import;

/** Reset historical import bookkeeping when a module's target tables are rolled back. */
interface HistoricalImportReset
{
    /** @param non-empty-list<string> $tables */
    public function clear(array $tables): void;

    /** @param non-empty-list<string> $tables */
    public function clearRejectedKeyTracking(array $tables): void;
}
