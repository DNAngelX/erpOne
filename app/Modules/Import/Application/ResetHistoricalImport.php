<?php

namespace App\Modules\Import\Application;

use App\Foundation\Import\HistoricalImportReset;
use Illuminate\Support\Facades\DB;

final class ResetHistoricalImport implements HistoricalImportReset
{
    public function clear(array $tables): void
    {
        $tableHashes = array_map(fn (string $table): string => hash('sha256', $table), $tables);

        DB::transaction(function () use ($tableHashes): void {
            $checkpoints = DB::table('import_checkpoints')->whereIn('source_table_hash', $tableHashes);
            $outcomes = DB::table('import_outcomes')->whereIn('checkpoint_id', (clone $checkpoints)->select('id'));

            (clone $outcomes)->whereNotNull('conflicting_key_hash')->delete();
            $outcomes->delete();
            $checkpoints->delete();
        });
    }

    public function clearRejectedKeyTracking(array $tables): void
    {
        $tableHashes = array_map(fn (string $table): string => hash('sha256', $table), $tables);

        DB::transaction(function () use ($tableHashes): void {
            $checkpoints = DB::table('import_checkpoints')->whereIn('source_table_hash', $tableHashes);
            DB::table('import_outcomes')->whereIn('checkpoint_id', (clone $checkpoints)->select('id'))
                ->where(fn ($query) => $query->whereNotNull('rejected_key_hash')->orWhere('rejected_key_checked', true))
                ->update(['rejected_key_hash' => null, 'rejected_key_checked' => false]);
            $checkpoints->update(['requires_provenance' => false, 'parent_stream_completed' => false]);
        });
    }
}
