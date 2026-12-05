<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_checkpoints', function (Blueprint $table): void {
            $table->boolean('parent_stream_completed')->default(false);
        });
        Schema::table('import_outcomes', function (Blueprint $table): void {
            $table->boolean('rejected_key_checked')->default(false);
            $table->index(['tenant_id', 'checkpoint_id', 'conflicting_key_hash'], 'import_tenant_conflicting_key_lookup');
            $table->index(['tenant_id', 'checkpoint_id', 'rejected_key_hash'], 'import_tenant_rejected_key_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('import_checkpoints', function (Blueprint $table): void {
            $table->dropColumn('parent_stream_completed');
        });
        Schema::table('import_outcomes', function (Blueprint $table): void {
            $table->dropIndex('import_tenant_conflicting_key_lookup');
            $table->dropIndex('import_tenant_rejected_key_lookup');
            $table->dropColumn('rejected_key_checked');
        });
    }
};
