<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\ExchangeDefinitions\Domain\ExchangeSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_restore_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('intake_hash', 64);
            $table->unique(['tenant_id', 'source_hash', 'snapshot_hash'], 'exchange_snapshot_source');
            $table->unique(['tenant_id', 'id'], 'exchange_snapshot_owner');
        });

        Schema::create('exchange_definitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->string('source_table', 40);
            $table->char('key_hash', 64);
            $table->ulid('parent_id')->nullable();
            $table->json('fields');
            $table->boolean('enabled')->default(false);
            $table->unique(['tenant_id', 'source_hash', 'source_table', 'key_hash'], 'exchange_definition_source');
            $table->unique(['tenant_id', 'source_hash', 'id'], 'exchange_definition_owner');
            $table->foreign(['tenant_id', 'source_hash', 'parent_id'], 'exchange_definition_parent')
                ->references(['tenant_id', 'source_hash', 'id'])->on('exchange_definitions')->restrictOnDelete();
        });

        Schema::create('exchange_retained_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->ulid('snapshot_id');
            $table->string('source_table', 40);
            $table->unsignedBigInteger('position');
            $table->longText('positional_payload');
            $table->unique(['tenant_id', 'snapshot_id', 'source_table', 'position'], 'exchange_retained_occurrence');
            $table->foreign(['tenant_id', 'snapshot_id'], 'exchange_retained_snapshot')
                ->references(['tenant_id', 'id'])->on('exchange_restore_snapshots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('exchange_definitions')) {
            // SQLite enforces the self-reference while dropping a populated table.
            DB::table('exchange_definitions')->whereNotNull('parent_id')->update(['parent_id' => null]);
        }

        Schema::dropIfExists('exchange_retained_rows');
        Schema::dropIfExists('exchange_definitions');
        Schema::dropIfExists('exchange_restore_snapshots');
        app(HistoricalImportReset::class)->clear(array_column(ExchangeSourceTable::cases(), 'value'));
    }
};
