<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_event_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('event_hash', 64);
            $table->string('source_id');
            $table->string('event_id');
            $table->string('origin_id');
            $table->string('channel_id');
            $table->unique(['tenant_id', 'event_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_event_receipts');
    }
};
