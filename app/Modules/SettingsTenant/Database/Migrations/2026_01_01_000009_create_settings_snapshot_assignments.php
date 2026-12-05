<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings_snapshot_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('source_hash', 64);
            $table->char('snapshot_hash', 64);
            $table->char('assignment_hash', 64)->nullable();
            $table->unique(['tenant_id', 'source_hash', 'snapshot_hash'], 'settings_snapshot_assignment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_snapshot_assignments');
    }
};
