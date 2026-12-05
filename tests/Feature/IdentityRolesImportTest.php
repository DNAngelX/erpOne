<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\ImportIdentityRoles;
use App\Modules\Identity\Domain\UserIdPosition;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\Import\Models\ImportOutcome;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\IdentityUsersImportFixture;
use Tests\Support\TenantSettingsFixture;

function roleMappingRows(): array
{
    $time = '2025-01-01 12:00:00';

    return [
        'plenty_user_role' => [71, 'Fixture reviewer', 1, 0, $time, $time, 'fixture note', null, 2],
        'plenty_user_role_link' => [71, 72],
        'plenty_user_role_permission' => [71, 'identity.roles.read', $time, $time],
        'plenty_user_role_permission_relation' => [71, 72, $time, $time, 1],
    ];
}

function stageRoleMappings(IdentityFixture $identity, array $rows, string $snapshot = 'role-snapshot'): array
{
    $readers = array_map(fn (array $table): SequentialRows => new SequentialRows($table), $rows);

    return app(TenantContext::class)->run($identity->tenant->id, fn () => app(ImportIdentityRoles::class)
        ->execute('fixture-source', $snapshot, $readers));
}

it('records each authorization occurrence with its immutable location and preserves access and keys across replay', function (): void {
    $tenant = IdentityFixture::create(['entries.read']);
    $tenant->token();
    $access = function (): array {
        $state = [];
        foreach (['roles', 'role_permissions', 'memberships', 'permissions', 'personal_access_tokens', 'users'] as $table) {
            $state[$table] = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->sort()->values()->all();
        }

        return $state;
    };
    $before = $access();
    $rows = array_map(fn (array $row): array => [$row, $row, array_slice($row, 1)], roleMappingRows());
    $previousIds = [];
    for ($run = 0; $run < 2; $run++) {
        expect(stageRoleMappings($tenant, $rows))->toBe(array_map('count', $rows));
        $this->assertDatabaseCount('import_checkpoints', 4);
        $this->assertDatabaseCount('import_outcomes', 12);
        foreach (array_keys($rows) as $table) {
            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $tenant->tenant->id, 'source_table_hash' => hash('sha256', $table),
                'snapshot_hash' => hash('sha256', 'role-snapshot'),
                'source_hash' => hash('sha256', serialize(['fixture-source', $table])), 'position' => 3,
            ])->sole();
            $outcomes = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();
            expect($outcomes->pluck('reason')->all())->toBe(['pending_authorization_review', 'pending_authorization_review', 'unknown_shape']);
            foreach ($outcomes as $index => $outcome) {
                expect((int) $outcome->position)->toBe($index + 1)
                    ->and($outcome->key_hash)->toBeNull()->and($outcome->target_id)->toBeNull()
                    ->and($outcome->rejected_key_hash)->toBeNull()->and($outcome->fingerprint)->toBeNull();
            }
            $ids = $outcomes->pluck('id')->all();
            if ($run === 1) {
                expect($ids)->toBe($previousIds[$table]);
            }
            $previousIds[$table] = $ids;
        }
        expect($access())->toBe($before);
    }

    $other = IdentityFixture::create();
    expect(stageRoleMappings($other, $rows))->toBe(array_map('count', $rows));
    expect(DB::table('import_outcomes')->where('tenant_id', $other->tenant->id)->count())->toBe(12);
    expect(DB::table('import_outcomes')->where('tenant_id', $tenant->tenant->id)->count())->toBe(12);
});

it('keeps unresolved role links staged when user or location identifiers coincide', function (): void {
    $intake = IdentityFixture::create([]);
    $other = IdentityFixture::create(['identity.roles.read']);
    $headers = $intake->headers();
    $user = array_fill(0, 80, null);
    $user[0] = 71;
    $rows = array_map(fn (array $row): array => [$row], roleMappingRows());
    $rows['plenty_user_role_link'][] = [71, 73];
    $assignmentCases = [
        'missing_assignment' => [],
        'ambiguous_assignment' => ['fixture-source' => [$intake->tenant->id, $other->tenant->id]],
    ];
    foreach ($assignmentCases as $snapshot => $assignments) {
        IdentityUsersImportFixture::import($intake, ['plenty_user' => [$user]], $snapshot, new UserIdPosition(1));
        TenantSettingsFixture::import($intake, TenantSettingsFixture::rows(), $snapshot, 'fixture-source', $assignments);
        expect(stageRoleMappings($intake, $rows, $snapshot))->toBe(array_map('count', $rows));
        $this->assertDatabaseHas('historical_user_identities', ['tenant_id' => $intake->tenant->id, 'source_key' => '71']);
        expect(DB::table('import_outcomes')->where('reason', $snapshot)->count())->toBe(5);
        $this->assertDatabaseCount('accounting_locations', 0);
        $this->assertDatabaseCount('stores', 0);
        $this->assertDatabaseCount('warehouses', 0);
        $this->getJson('/api/v1/roles', $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    }
    expect(DB::table('import_outcomes')->where('reason', 'pending_authorization_review')->count())->toBe(10);
    $this->assertDatabaseCount('roles', 2);
    $this->assertDatabaseCount('memberships', 2);
    $this->assertDatabaseCount('role_permissions', 1);
});

it('resumes at the last atomic role staging checkpoint after a failed second occurrence', function (): void {
    $tenant = IdentityFixture::create();
    $rows = array_map(fn (array $row): array => [$row, $row], roleMappingRows());
    $interrupt = true;
    ImportOutcome::created(function (ImportOutcome $outcome) use (&$interrupt): void {
        if ($interrupt && (int) $outcome->position === 2) {
            throw new RuntimeException('fixture interruption');
        }
    });
    expect(fn () => stageRoleMappings($tenant, $rows))->toThrow(RuntimeException::class, 'fixture interruption');
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseHas('import_checkpoints', ['position' => 1]);
    $first = DB::table('import_outcomes')->sole()->id;

    $interrupt = false;
    expect(stageRoleMappings($tenant, $rows))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('import_outcomes', 8);
    $this->assertDatabaseHas('import_outcomes', ['id' => $first, 'position' => 1]);
});

it('can reset only the role streams and replay them without disturbing provisioned grants', function (): void {
    $tenant = IdentityFixture::create(['identity.roles.read']);
    $rows = array_map(fn (array $row): array => [$row], roleMappingRows());
    IdentityUsersImportFixture::import($tenant, ['plenty_authorized_users' => [array_fill(0, 8, null)]], 'role-snapshot');
    stageRoleMappings($tenant, $rows);
    $migration = require app_path('Modules/Identity/Database/Migrations/2026_01_01_000013_register_identity_roles.php');
    $migration->down();
    $this->assertDatabaseCount('import_checkpoints', 10);
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseHas('role_permissions', ['permission' => 'identity.roles.read', 'role_id' => $tenant->roleId]);
    $migration->up();
    expect(stageRoleMappings($tenant, $rows))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('import_outcomes', 5);
});
