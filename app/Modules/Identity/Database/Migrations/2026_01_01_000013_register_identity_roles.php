<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\Identity\Application\ImportIdentityRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => 'identity.roles.read']);
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clear(array_keys(ImportIdentityRoles::TABLES));
    }
};
