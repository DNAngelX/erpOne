<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\ExchangeMonitoring\Domain\MonitoringSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_monitoring_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('source_table', 40);
            $table->longText('installation');
            $table->longText('snapshot');
            $table->unsignedBigInteger('row_position');
            $table->longText('positional_payload');
        });

        Schema::create('exchange_monitoring_snapshot_assignments', function (Blueprint $table): void {
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('assignment_hash', 64);
            $table->primary(['tenant_id', 'source_hash', 'snapshot_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_monitoring_rows');
        Schema::dropIfExists('exchange_monitoring_snapshot_assignments');
        app(HistoricalImportReset::class)->clear(array_column(MonitoringSourceTable::cases(), 'value'));
    }
};
