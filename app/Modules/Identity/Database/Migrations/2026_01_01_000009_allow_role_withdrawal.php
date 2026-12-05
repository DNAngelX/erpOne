<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            $table->ulid('role_id')->nullable()->change();
        });

        DB::table('permissions')->insertOrIgnore(['name' => 'identity.roles.revoke']);
    }

    public function down(): void
    {
        if (DB::table('memberships')->whereNull('role_id')->exists()) {
            throw new LogicException('Resolve roleless memberships before restoring the required role constraint.');
        }

        Schema::table('memberships', function (Blueprint $table): void {
            $table->ulid('role_id')->change();
        });

        // Preserve explicitly provisioned grants across a rollback.
    }
};
