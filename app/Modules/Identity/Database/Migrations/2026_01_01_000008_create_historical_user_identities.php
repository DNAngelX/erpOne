<?php

use App\Foundation\Import\HistoricalImportReset;
use App\Modules\Identity\Application\ImportIdentityUsers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_user_identities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('source_system');
            $table->char('source_hash', 64);
            $table->string('source_key');
            $table->unique(['tenant_id', 'source_hash', 'source_key'], 'historical_user_source_identity');
        });

        DB::table('permissions')->insertOrIgnore(['name' => 'identity.me.read']);
    }

    public function down(): void
    {
        app(HistoricalImportReset::class)->clear(array_keys(ImportIdentityUsers::TABLES));
        Schema::dropIfExists('historical_user_identities');
    }
};
