<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => 'channels.settings.write']);
    }

    public function down(): void
    {
        // Preserve explicit role grants if channel settings is rolled back.
    }
};
