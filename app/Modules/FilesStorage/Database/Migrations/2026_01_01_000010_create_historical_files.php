<?php

use App\Foundation\Import\HistoricalImportReset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->json('positions');
            $table->char('expected_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clear(['plenty_files']);
        Schema::dropIfExists('historical_files');
    }
};
