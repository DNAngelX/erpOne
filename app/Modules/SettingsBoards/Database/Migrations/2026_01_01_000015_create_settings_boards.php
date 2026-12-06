<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings_boards', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('settings_board_visibility', function (Blueprint $table): void {
            $this->boardReference($table, 'settings_board_visibility_owner');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['tenant_id', 'board_id', 'user_id']);
        });

        Schema::create('settings_board_columns', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $this->boardReference($table, 'settings_board_column_owner');
            $table->string('name');
            $table->timestamps();
            $table->unique(['tenant_id', 'board_id', 'id'], 'settings_board_column_identity');
        });

        Schema::create('settings_board_tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $this->boardReference($table, 'settings_board_task_owner');
            $table->ulid('column_id');
            $table->string('title');
            $table->string('object_type', 32)->nullable();
            $table->ulid('object_id')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'board_id', 'column_id'], 'settings_board_task_column');
            $table->foreign(['tenant_id', 'board_id', 'column_id'], 'settings_board_task_column_owner')
                ->references(['tenant_id', 'board_id', 'id'])->on('settings_board_columns')->restrictOnDelete();
        });
    }

    private function boardReference(Blueprint $table, string $constraint): void
    {
        $table->ulid('tenant_id');
        $table->ulid('board_id');
        $table->foreign(['tenant_id', 'board_id'], $constraint)
            ->references(['tenant_id', 'id'])->on('settings_boards')->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_board_tasks');
        Schema::dropIfExists('settings_board_columns');
        Schema::dropIfExists('settings_board_visibility');
        Schema::dropIfExists('settings_boards');
    }
};
