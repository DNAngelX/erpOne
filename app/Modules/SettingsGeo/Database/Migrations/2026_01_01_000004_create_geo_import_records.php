<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geo_import_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->text('source_system');
            $table->char('source_hash', 64);
            $table->string('source_table', 40);
            $table->char('source_key', 64);
            $table->string('disposition', 24);
            $table->json('projection');
            $table->json('retained_positions');
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unique(['tenant_id', 'source_hash', 'source_table', 'source_key'], 'geo_import_identity');
            $table->unique(['tenant_id', 'source_hash', 'id'], 'geo_import_owner');
            $table->foreign(['tenant_id', 'source_hash', 'country_id'], 'geo_country_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('geo_import_records')->onDelete('no action');
            $table->foreign(['tenant_id', 'source_hash', 'currency_id'], 'geo_currency_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('geo_import_records')->onDelete('no action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geo_import_records');
    }
};
