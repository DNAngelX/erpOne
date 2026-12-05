<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\UserIdPosition;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use LogicException;
use Tests\Support\IdentityFixture;
use Tests\Support\IdentityUsersImportFixture;
use Tests\TestCase;

final class IdentityUsersRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_provenance_survives_until_identity_rollback_and_replay_recreates_the_target(): void
    {
        $tenant = IdentityFixture::create();
        $rows = [];
        foreach (IdentityUsersImportFixture::TABLES as $table => [$width]) {
            $rows[$table] = [array_fill(0, $width, 72)];
        }
        $run = fn (): array => IdentityUsersImportFixture::import($tenant, $rows, 'confirmed', new UserIdPosition(1));
        $counts = array_map('count', $rows);
        $this->assertSame($counts, $run());
        $this->assertDatabaseCount('import_checkpoints', 10);
        $this->assertDatabaseMissing('import_checkpoints', ['requires_provenance' => false]);

        $provenance = require app_path('Modules/Import/Database/Migrations/2026_01_01_000005_track_import_checkpoint_source_tables.php');
        try {
            $provenance->down();
            $this->fail('Identity checkpoints must prevent removal of their provenance.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('dependent target module', $exception->getMessage());
        }
        $this->assertDatabaseCount('import_outcomes', 10);
        $this->assertDatabaseHas('historical_user_identities', ['tenant_id' => $tenant->tenant->id, 'source_key' => '72']);

        $identity = require app_path('Modules/Identity/Database/Migrations/2026_01_01_000008_create_historical_user_identities.php');
        $identity->down();
        $this->assertDatabaseCount('import_outcomes', 0);
        $this->assertDatabaseCount('import_checkpoints', 0);

        $rejectedKeys = require app_path('Modules/Import/Database/Migrations/2026_01_01_000005_verify_import_rejected_keys.php');
        $rejectedKeys->down();
        $provenance->down();
        $provenance->up();
        $rejectedKeys->up();
        $identity->up();
        $this->assertSame($counts, $run());
        $this->assertDatabaseCount('import_checkpoints', 10);
        $this->assertDatabaseCount('import_outcomes', 10);
        $this->assertDatabaseCount('historical_user_identities', 1);
        $this->assertDatabaseHas('historical_user_identities', ['tenant_id' => $tenant->tenant->id, 'source_key' => '72']);
    }
}
