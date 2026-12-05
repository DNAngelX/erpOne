<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\SettingsGeo\Domain\GeoSourceTable;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // The country importer records keys using the Core Import provenance schema.
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clearRejectedKeyTracking([GeoSourceTable::Country->value]);
    }
};
