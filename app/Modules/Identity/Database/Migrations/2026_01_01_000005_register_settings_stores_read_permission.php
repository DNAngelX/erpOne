<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => 'settings.stores.read']);
    }

    public function down(): void
    {
        // Preserve explicit role grants if the endpoint migration is rolled back.
    }
};
