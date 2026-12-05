<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->ulid('tenant_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 96);
            $table->string('subject_id', 64);
            $table->uuid('request_id')->nullable();
            $table->timestamp('occurred_at');
            $table->index(['tenant_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
    }
};
