<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\SettingsMisc\Application\ImportMiscSettings;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Core Import owns the persisted outcomes and checkpoints.
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clear(array_keys(ImportMiscSettings::TABLES));
    }
};
