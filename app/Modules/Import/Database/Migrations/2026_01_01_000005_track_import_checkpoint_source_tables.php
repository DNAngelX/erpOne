<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_checkpoints', function (Blueprint $table): void {
            $table->char('source_table_hash', 64)->nullable()->index();
            $table->boolean('requires_provenance')->default(false);
        });
        Schema::table('import_outcomes', function (Blueprint $table): void {
            $table->char('rejected_key_hash', 64)->nullable();
            $table->char('replayed_key_hash', 64)->nullable();
            $table->index(['checkpoint_id', 'rejected_key_hash'], 'import_rejected_key_lookup');
            $table->index(['checkpoint_id', 'replayed_key_hash'], 'import_replayed_key_lookup');
        });
    }

    public function down(): void
    {
        $hasDependentCheckpoints = DB::table('import_checkpoints')->where('requires_provenance', true)->exists();
        $hasOccurrenceMarkers = DB::table('import_outcomes')->whereNotNull('rejected_key_hash')->orWhereNotNull('replayed_key_hash')->exists();
        if ($hasDependentCheckpoints || $hasOccurrenceMarkers) {
            throw new LogicException('Roll back the dependent target module before removing its import provenance.');
        }

        Schema::table('import_outcomes', function (Blueprint $table): void {
            $table->dropIndex('import_rejected_key_lookup');
            $table->dropIndex('import_replayed_key_lookup');
            $table->dropColumn(['rejected_key_hash', 'replayed_key_hash']);
        });

        Schema::table('import_checkpoints', function (Blueprint $table): void {
            $table->dropIndex(['source_table_hash']);
            $table->dropColumn(['source_table_hash', 'requires_provenance']);
        });
    }
};
