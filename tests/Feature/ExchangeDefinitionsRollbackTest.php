<?php

namespace Tests\Feature;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeDefinitions\Application\RestoreExchangeDefinitions;
use App\Modules\ExchangeDefinitions\Domain\ConfirmedExchangeMapping;
use App\Modules\ExchangeDefinitions\Domain\ExchangeSourceTable;
use App\Modules\Identity\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ExchangeDefinitionsRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_rolls_back_populated_exchange_tables_and_restores_the_same_snapshot(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $tenantId = Tenant::factory()->create()->id;
        $export = ExchangeSourceTable::Export;
        $filter = ExchangeSourceTable::Filter;
        $rows = array_fill_keys(array_column(ExchangeSourceTable::cases(), 'value'), []);
        $rows[$export->value] = [['Export fixture', 'export-1', null, null, null, null, null, null, null]];
        $rows[$filter->value] = [['Filter fixture', 'filter-1', 'export-1', null, null, null]];
        $readers = array_map(fn (array $table): \Closure => fn (int $offset): array => array_slice($table, $offset), $rows);
        $restore = fn (): array => app(TenantContext::class)->run(
            $tenantId,
            fn (): array => app(RestoreExchangeDefinitions::class)->execute(
                'fixture-installation',
                'fixture-snapshot',
                ['fixture-installation' => [$tenantId]],
                $readers,
                [
                    $export->value => new ConfirmedExchangeMapping($export, 2, ['label' => 1], ['export-1']),
                    $filter->value => new ConfirmedExchangeMapping($filter, 2, ['label' => 1], ['filter-1'], 3),
                ],
            ),
        );

        $this->assertSame(array_map('count', $rows), $restore());
        $previousExport = DB::table('exchange_definitions')->where('source_table', $export->value)->sole();
        $this->assertDatabaseHas('exchange_definitions', ['source_table' => $filter->value, 'parent_id' => $previousExport->id]);
        $this->assertDatabaseCount('import_outcomes', 2);

        $migration = require app_path('Modules/ExchangeDefinitions/Database/Migrations/2026_01_01_000016_create_exchange_definitions.php');
        $migration->down();
        try {
            foreach (['exchange_definitions', 'exchange_restore_snapshots', 'exchange_retained_rows'] as $table) {
                $this->assertFalse(Schema::hasTable($table));
            }
            $this->assertDatabaseCount('import_checkpoints', 0);
            $this->assertDatabaseCount('import_outcomes', 0);
        } finally {
            $migration->up();
        }

        $this->assertSame(array_map('count', $rows), $restore());
        $restoredExport = DB::table('exchange_definitions')->where('source_table', $export->value)->sole();
        $this->assertNotSame($previousExport->id, $restoredExport->id);
        $this->assertDatabaseHas('exchange_definitions', ['source_table' => $filter->value, 'parent_id' => $restoredExport->id, 'enabled' => false]);
        $this->assertDatabaseCount('exchange_retained_rows', 2);
        $this->assertDatabaseCount('import_outcomes', 2);
    }
}
