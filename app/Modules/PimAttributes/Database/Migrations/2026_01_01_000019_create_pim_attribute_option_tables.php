<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\PimAttributes\Application\AttributeOptionSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attribute_definitions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'pim_attribute_tenant_id');
        });

        Schema::create('attribute_values', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('attribute_id');
            $table->bigInteger('position');
            $table->foreign(['tenant_id', 'attribute_id'], 'pim_value_attribute')
                ->references(['tenant_id', 'id'])->on('attribute_definitions')->restrictOnDelete();
            $table->unique(['tenant_id', 'id'], 'pim_value_tenant_id');
            $table->index(['tenant_id', 'attribute_id', 'position', 'id'], 'pim_value_order');
        });

        Schema::create('attribute_value_translations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('attribute_value_id');
            $table->string('language');
            $table->char('language_hash', 64);
            $table->longText('name');
            $table->foreign(['tenant_id', 'attribute_value_id'], 'pim_value_translation_owner')
                ->references(['tenant_id', 'id'])->on('attribute_values')->restrictOnDelete();
            $table->unique(['tenant_id', 'attribute_value_id', 'language_hash'], 'pim_value_translation_language');
        });

        Schema::create('attribute_variant_combinations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('family_key');
            $table->char('family_hash', 64);
            $table->char('selection_hash', 64);
            $table->json('value_ids');
            $table->unique(['tenant_id', 'family_hash', 'selection_hash'], 'pim_variant_combination_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attribute_variant_combinations');
        Schema::dropIfExists('attribute_value_translations');
        Schema::dropIfExists('attribute_values');

        Schema::table('attribute_definitions', function (Blueprint $table): void {
            $table->dropUnique('pim_attribute_tenant_id');
        });

        app(HistoricalImportReset::class)->clear(array_column(AttributeOptionSourceTable::cases(), 'value'));
    }
};
