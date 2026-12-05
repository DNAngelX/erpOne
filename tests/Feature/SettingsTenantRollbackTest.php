<?php

namespace Tests\Feature;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;
use Tests\TestCase;

final class SettingsTenantRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_same_snapshot_reimports_after_a_module_rollback(): void
    {
        $fixture = IdentityFixture::create();
        $rows = TenantSettingsFixture::rows();
        TenantSettingsFixture::import($fixture, $rows);

        $provenance = require app_path('Modules/Import/Database/Migrations/2026_01_01_000005_track_import_checkpoint_source_tables.php');
        $this->assertDatabaseCount('import_checkpoints', 3);
        $this->assertDatabaseMissing('import_outcomes', ['reason' => 'changed_row']);
        try {
            $provenance->down();
            $this->fail('The provenance migration must refuse an out-of-order rollback after a clean import.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('dependent target module', $exception->getMessage());
        }

        $changed = $rows;
        $changed['plenty_webstore'][0][3] = 'Conflicting shop';
        TenantSettingsFixture::import($fixture, $changed, 'conflicting-snapshot');
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row']);
        try {
            $provenance->down();
            $this->fail('The provenance migration must refuse an out-of-order rollback.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('dependent target module', $exception->getMessage());
        }
        $this->assertDatabaseHas('import_outcomes', ['replayed_key_hash' => hash('sha256', '72')]);

        $tenantId = $fixture->tenant->id;
        app(TenantContext::class)->run($tenantId, fn (): int => app(HistoricalRows::class)->execute(
            'fixture-source',
            'fixture-independent-table',
            'snapshot',
            fn (int $offset): array => array_slice([['9']], $offset),
            1,
            fn (array $row): string => $row[0],
            fn (): string => 'independent-destination',
        ));

        $migration = require app_path('Modules/SettingsTenant/Database/Migrations/2026_01_01_000006_create_settings_tenant_identities.php');
        $assignmentMigration = require app_path('Modules/SettingsTenant/Database/Migrations/2026_01_01_000009_create_settings_snapshot_assignments.php');
        $this->assertDatabaseCount('settings_snapshot_assignments', 2);
        $assignmentMigration->down();
        $migration->down();
        $this->assertDatabaseCount('import_checkpoints', 1);
        $this->assertDatabaseCount('import_outcomes', 1);
        $this->assertDatabaseHas('import_outcomes', ['target_id' => 'independent-destination']);
        $migration->up();
        $assignmentMigration->up();

        $this->assertDatabaseCount('settings_snapshot_assignments', 0);
        $this->assertSame(array_map('count', $rows), TenantSettingsFixture::import($fixture, $rows));
        $this->assertDatabaseCount('stores', 2);
        $this->assertDatabaseCount('warehouses', 1);
        $this->assertDatabaseCount('accounting_locations', 2);
        $this->assertDatabaseCount('import_checkpoints', 4);
        $this->assertDatabaseCount('settings_snapshot_assignments', 1);
    }
}
