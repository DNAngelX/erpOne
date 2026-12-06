<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\LegacySync\Domain\LegacySyncTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_sync_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('intake_hash', 64);
            $table->unique(['tenant_id', 'source_hash', 'snapshot_hash'], 'legacy_sync_snapshot_source');
            $table->unique(['tenant_id', 'id'], 'legacy_sync_snapshot_owner');
        });

        Schema::create('legacy_sync_definitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->string('source_table', 48);
            $table->char('key_hash', 64);
            $table->longText('fields');
            $table->boolean('enabled')->default(false);
            $table->unique(['tenant_id', 'source_hash', 'source_table', 'key_hash'], 'legacy_sync_definition_source');
        });

        Schema::create('legacy_sync_retained_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->ulid('snapshot_id');
            $table->string('source_table', 48);
            $table->unsignedBigInteger('position');
            $table->longText('positional_payload');
            $table->unique(['tenant_id', 'snapshot_id', 'source_table', 'position'], 'legacy_sync_retained_occurrence');
            $table->foreign(['tenant_id', 'snapshot_id'], 'legacy_sync_retained_snapshot')
                ->references(['tenant_id', 'id'])->on('legacy_sync_snapshots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_sync_retained_rows');
        Schema::dropIfExists('legacy_sync_definitions');
        Schema::dropIfExists('legacy_sync_snapshots');
        app(HistoricalImportReset::class)->clear(array_column(LegacySyncTable::cases(), 'value'));
    }
};
