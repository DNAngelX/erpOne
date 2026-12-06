<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\PimProperties\Domain\PropertySourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retained_property_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('source_table', 64);
            $table->longText('installation');
            $table->longText('snapshot');
            $table->unsignedBigInteger('row_position');
            $table->longText('payload');
        });

        Schema::create('pim_property_snapshot_assignments', function (Blueprint $table): void {
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('assignment_hash', 64);
            $table->primary(['tenant_id', 'source_hash', 'snapshot_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retained_property_rows');
        Schema::dropIfExists('pim_property_snapshot_assignments');
        app(HistoricalImportReset::class)->clear(array_column(PropertySourceTable::cases(), 'value'));
    }
};
