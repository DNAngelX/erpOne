<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\AnalyticsSettings\Application\ImportAnalyticsSettings;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Core Import owns analytics staging and checkpoints.
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clear([ImportAnalyticsSettings::TABLE]);
    }
};
