<?php

namespace Tests\Feature;

use App\Foundation\Import\HistoricalImportReset;
use App\Foundation\Import\HistoricalRowDispositions;
use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeMonitoring\Application\ArchiveExchangeMonitoring;
use App\Modules\Identity\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ExchangeMonitoringRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_removes_only_monitoring_streams_on_rollback_and_can_reimport(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $tenant = Tenant::factory()->create()->id;
        $context = app(TenantContext::class);
        $archive = fn (): array => $context->run(
            $tenant,
            fn (): array => app(ArchiveExchangeMonitoring::class)->execute(
                'rollback-fixture',
                'snapshot',
                ['rollback-fixture' => [$tenant]],
                ['plenty_api_log' => fn (int $offset): array => array_slice([array_fill(0, 9, null)], $offset)],
            ),
        );
        $unrelatedTable = 'unrelated-fixture-table';
        try {
            $context->run($tenant, fn (): int => app(HistoricalRowDispositions::class)->recordDisposition(
                'rollback-fixture',
                $unrelatedTable,
                'snapshot',
                fn (int $offset): array => array_slice([[1]], $offset),
                1,
                HistoricalRowRejection::SourceHistory,
            ));
            $unrelatedCheckpoint = (array) DB::table('import_checkpoints')->sole();
            $unrelatedOutcome = (array) DB::table('import_outcomes')->sole();

            $this->assertSame(['plenty_api_log' => 1], $archive());
            $original = DB::table('archived_monitoring_rows')->sole()->id;
            $this->assertDatabaseCount('import_outcomes', 2);

            $migration = require app_path('Modules/ExchangeMonitoring/Database/Migrations/2026_01_01_000020_create_exchange_monitoring_archive.php');
            $migration->down();
            try {
                $this->assertFalse(Schema::hasTable('archived_monitoring_rows'));
                $this->assertFalse(Schema::hasTable('exchange_monitoring_snapshot_assignments'));
                $this->assertSame($unrelatedCheckpoint, (array) DB::table('import_checkpoints')->sole());
                $this->assertSame($unrelatedOutcome, (array) DB::table('import_outcomes')->sole());
            } finally {
                $migration->up();
            }

            $this->assertSame(['plenty_api_log' => 1], $archive());
            $this->assertNotSame($original, DB::table('archived_monitoring_rows')->sole()->id);
            $this->assertDatabaseCount('import_outcomes', 2);
        } finally {
            app(HistoricalImportReset::class)->clear([$unrelatedTable]);
        }
    }
}
