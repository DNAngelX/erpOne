<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('status', 12);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at', 'id']);
            $table->index(['tenant_id', 'name', 'id']);
            $table->index(['tenant_id', 'status', 'created_at', 'id']);
        });

        Schema::create('reference_outbox', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('entry_id');
            $table->string('event_type', 80);
            $table->timestamp('available_at');
            $table->timestamp('processed_at')->nullable();
            $table->foreign(['tenant_id', 'entry_id'])->references(['tenant_id', 'id'])->on('reference_entries')->restrictOnDelete();
            $table->index(['processed_at', 'available_at', 'id']);
            $table->unique(['tenant_id', 'entry_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_outbox');
        Schema::dropIfExists('reference_entries');
    }
};
