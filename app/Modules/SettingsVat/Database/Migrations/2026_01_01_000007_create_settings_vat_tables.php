<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\SettingsVat\Domain\VatSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_configurations', function (Blueprint $table): void {
            $this->identity($table, 'vat');
            $table->unsignedBigInteger('country_source_id');
            $table->unsignedBigInteger('country_id');
            $table->string('margin_scheme');
            $table->string('evidence_status', 16);
            $table->char('started_at', 10)->nullable();
            $table->char('invalid_from', 10)->nullable();
            $table->json('rates')->nullable();
            $table->index(['tenant_id', 'source_hash', 'location_id', 'country_id', 'started_at'], 'vat_effective_lookup');
            $table->foreign(['tenant_id', 'source_hash', 'country_id'], 'vat_country_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('geo_import_records')->restrictOnDelete();
        });

        Schema::create('posting_accounts', function (Blueprint $table): void {
            $this->identity($table, 'posting');
            $table->string('type');
            $table->bigInteger('position');
            $table->string('subtype');
            $table->string('name');
            $table->string('account');
            $table->index(['tenant_id', 'source_hash', 'location_id', 'position', 'id'], 'posting_location_page');
        });

    }

    private function identity(Blueprint $table, string $prefix): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
        $table->char('source_hash', 64);
        $table->string('source_installation');
        $table->unsignedBigInteger('source_id');
        $table->unsignedBigInteger('location_source_id');
        $table->ulid('location_id');
        $table->json('retained_positions');
        $table->boolean('disputed')->default(false);
        $table->unique(['tenant_id', 'source_hash', 'source_id'], $prefix.'_source_identity');
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_accounts');
        Schema::dropIfExists('vat_configurations');
        app(HistoricalImportReset::class)->clear(array_column(VatSourceTable::cases(), 'value'));
    }
};
