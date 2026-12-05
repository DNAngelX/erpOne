<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\SettingsTenant\Domain\IdentitySourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $this->identity($table, 'stores');
            $table->string('type');
            $table->unsignedBigInteger('store_identifier');
            $table->json('retained_positions');
            $table->unique(['tenant_id', 'source_hash', 'id'], 'stores_owner');
            $table->index(['tenant_id', 'name', 'id'], 'stores_page');
        });

        Schema::create('warehouses', function (Blueprint $table): void {
            $this->identity($table, 'warehouses');
            $table->unsignedBigInteger('type_id');
            $table->unsignedBigInteger('storage_location_type');
            $table->unsignedBigInteger('storage_location_zone');
            $table->unsignedBigInteger('logistics_type');
            $table->json('retained_positions');
        });

        Schema::create('accounting_locations', function (Blueprint $table): void {
            $this->identity($table, 'accounting_locations');
            $table->unsignedBigInteger('country_source_id');
            $table->ulid('store_id');
            $table->foreign(['tenant_id', 'source_hash', 'store_id'], 'accounting_location_store_owner')
                ->references(['tenant_id', 'source_hash', 'id'])->on('stores')->restrictOnDelete();
        });
    }

    private function identity(Blueprint $table, string $name): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
        $table->string('source_installation');
        $table->char('source_hash', 64);
        $table->unsignedBigInteger('source_id');
        $table->string('name');
        $table->unique(['tenant_id', 'source_hash', 'source_id'], $name.'_source_identity');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_locations');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('stores');
        app(HistoricalImportReset::class)->clear(array_column(IdentitySourceTable::cases(), 'value'));
    }
};
