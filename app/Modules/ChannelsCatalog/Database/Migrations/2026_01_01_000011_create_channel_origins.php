<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_origins', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('origin_hash', 64);
            $table->string('origin_id');
            $table->string('channel_id');
            $table->unique(['tenant_id', 'origin_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_origins');
    }
};
