<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            ['name' => 'settings.boards.read'],
            ['name' => 'settings.boards.write'],
        ]);
    }

    public function down(): void
    {
        // Preserve explicit role grants if Boards is rolled back.
    }
};
