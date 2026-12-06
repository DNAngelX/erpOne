<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\PimAttributes\Domain\AttributeSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attribute_definitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->string('source_id', 21);
            $table->longText('backend_name');
            $table->bigInteger('position');
            $table->longText('amazon_attribute');
            $table->longText('fruugo_attribute');
            $table->longText('la_redoute_attribute');
            $table->longText('type_of_selection_in_online_store');
            $table->json('retained_positions');
            $table->unique(['tenant_id', 'source_hash', 'id'], 'pim_attribute_owner');
            $table->unique(['tenant_id', 'source_hash', 'source_id'], 'pim_attribute_source');
            $table->index(['tenant_id', 'position', 'id']);
        });

        Schema::create('attribute_translations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->char('source_hash', 64);
            $table->ulid('attribute_id');
            $table->string('language');
            $table->longText('name');
            $table->foreign(['tenant_id', 'source_hash', 'attribute_id'], 'pim_attribute_translation_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('attribute_definitions')->restrictOnDelete();
            $table->index(['tenant_id', 'attribute_id', 'language', 'id'], 'pim_attribute_translation_order');
        });

        Schema::create('pim_attribute_snapshot_assignments', function (Blueprint $table): void {
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('assignment_hash', 64);
            $table->primary(['tenant_id', 'source_hash', 'snapshot_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attribute_translations');
        Schema::dropIfExists('attribute_definitions');
        Schema::dropIfExists('pim_attribute_snapshot_assignments');
        app(HistoricalImportReset::class)->clear(array_column(AttributeSourceTable::cases(), 'value'));
    }
};
