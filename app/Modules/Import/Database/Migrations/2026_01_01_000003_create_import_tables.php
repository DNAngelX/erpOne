<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->unsignedBigInteger('position');
            $table->unique(['tenant_id', 'source_hash', 'snapshot_hash'], 'import_snapshot');
            $table->unique(['tenant_id', 'source_hash', 'id'], 'import_checkpoint_owner');
        });

        Schema::create('import_outcomes', function (Blueprint $table): void {
            $table->id();
            $table->ulid('tenant_id');
            $table->char('source_hash', 64);
            $table->unsignedBigInteger('checkpoint_id');
            $table->unsignedBigInteger('position');
            $table->char('key_hash', 64)->nullable();
            $table->string('target_id')->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->char('conflicting_key_hash', 64)->nullable();
            $table->string('reason', 32)->nullable();
            $table->unique(['tenant_id', 'source_hash', 'key_hash'], 'import_record_identity');
            $table->unique(['checkpoint_id', 'position']);
            $table->foreign(['tenant_id', 'source_hash', 'conflicting_key_hash'], 'import_conflicting_identity')
                ->references(['tenant_id', 'source_hash', 'key_hash'])->on('import_outcomes')->restrictOnDelete();
            $table->foreign(['tenant_id', 'source_hash', 'checkpoint_id'], 'import_outcome_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('import_checkpoints')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $dropTables = static function (): void {
            Schema::dropIfExists('import_outcomes');
            Schema::dropIfExists('import_checkpoints');
        };
        if (DB::getDriverName() !== 'sqlite') {
            $dropTables();

            return;
        }

        DB::transaction(function () use ($dropTables): void {
            if (Schema::hasTable('import_outcomes')) {
                // SQLite deletes rows during DROP TABLE and enforces the self-reference's RESTRICT action.
                DB::table('import_outcomes')->whereNotNull('conflicting_key_hash')->delete();
            }
            $dropTables();
        });
    }
};
