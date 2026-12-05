<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\SettingsUnits\Domain\UnitSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->string('source_id', 20);
            $table->string('iso_code');
            $table->json('retained_positions');
            $table->unique(['tenant_id', 'source_hash', 'id']);
            $table->unique(['tenant_id', 'source_hash', 'source_id']);
            $table->index(['tenant_id', 'iso_code', 'id']);
        });

        Schema::create('unit_names', function (Blueprint $table): void {
            $this->linkedIdentity($table, 'unit_names_owner');
            $table->string('language');
            $table->string('name');
            $table->index(['tenant_id', 'unit_id', 'language', 'id']);
        });

        Schema::create('unit_combinations', function (Blueprint $table): void {
            $this->linkedIdentity($table, 'unit_combinations_owner');
            $table->longText('content');
            $table->json('retained_positions');
        });
    }

    private function linkedIdentity(Blueprint $table, string $constraint): void
    {
        $table->ulid('id')->primary();
        $table->ulid('tenant_id');
        $table->char('source_hash', 64);
        $table->ulid('unit_id');
        $table->foreign(['tenant_id', 'source_hash', 'unit_id'], $constraint)
            ->references(['tenant_id', 'source_hash', 'id'])->on('units')->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_combinations');
        Schema::dropIfExists('unit_names');
        Schema::dropIfExists('units');
        app(HistoricalImportReset::class)->clear(array_column(UnitSourceTable::cases(), 'value'));
    }
};
