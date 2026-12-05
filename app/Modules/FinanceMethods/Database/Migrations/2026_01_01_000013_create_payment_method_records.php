<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\FinanceMethods\Domain\PaymentSourceTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_intakes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('assignment_hash', 64);
            $table->unique(['tenant_id', 'source_hash', 'snapshot_hash'], 'payment_snapshot_assignment');
        });
        Schema::create('payment_method_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('source_installation');
            $table->char('source_hash', 64);
            $table->string('source_table', 64);
            $table->char('source_key_hash', 64);
            $table->string('historical_id')->nullable();
            $table->string('disposition', 64);
            $table->longText('retained_positions');
            $table->unique(['tenant_id', 'source_hash', 'source_table', 'source_key_hash'], 'payment_source_identity');
            $table->index(['tenant_id', 'disposition', 'historical_id', 'id'], 'payment_catalog_page');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_method_records');
        Schema::dropIfExists('payment_intakes');
        app(HistoricalImportReset::class)->clear(array_column(PaymentSourceTable::cases(), 'value'));
    }
};
