<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\ChannelsSettings\Application\ImportChannelSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->char('channel_hash', 64);
            $table->string('channel_id');
            $table->boolean('enabled');
            $table->unique(['tenant_id', 'channel_hash'], 'channel_settings_identity');
            $table->unique(['tenant_id', 'id'], 'channel_settings_owner');
        });

        Schema::create('channel_adapter_references', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('channel_setting_id');
            $table->char('adapter_hash', 64);
            $table->string('adapter_id');
            $table->ulid('account_id');
            $table->ulid('reference_id');
            $table->unique(['tenant_id', 'channel_setting_id', 'adapter_hash', 'account_id'], 'channel_adapter_account');
            $table->foreign(['tenant_id', 'channel_setting_id'], 'channel_adapter_settings_owner')
                ->references(['tenant_id', 'id'])->on('channel_settings')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_adapter_references');
        Schema::dropIfExists('channel_settings');
        app(HistoricalImportReset::class)->clear(array_keys(ImportChannelSettings::TABLES));
    }
};
