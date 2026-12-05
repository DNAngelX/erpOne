<?php

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\ImportIdentityUsers;
use App\Modules\Identity\Domain\UserIdPosition;
use App\Modules\Identity\Models\HistoricalUserIdentity;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\IdentityUsersImportFixture;

function identityAccessState(): array
{
    $state = [];
    foreach (['users', 'personal_access_tokens', 'password_reset_tokens', 'sessions', 'memberships', 'roles', 'permissions', 'role_permissions'] as $table) {
        $state[$table] = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->sort()->values()->all();
    }

    return $state;
}

it('accounts for every identity table on import and replay without projecting private rows or granting access', function (): void {
    $tenant = IdentityFixture::create(['entries.read']);
    $tenant->token();
    $before = identityAccessState();
    $expected = IdentityUsersImportFixture::TABLES;
    $rows = [];
    foreach ($expected as $table => [$width]) {
        $row = array_fill(0, $width, 'private-fixture');
        $row[0] = 71;
        $rows[$table] = [$row];
    }

    for ($run = 0; $run < 2; $run++) {
        $this->assertSame(array_fill_keys(array_keys($expected), 1), IdentityUsersImportFixture::import($tenant, $rows, 'immutable-a'));
        foreach ($expected as $table => [, $reason]) {
            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $tenant->tenant->id,
                'source_hash' => hash('sha256', serialize(['fixture-source', $table])),
                'source_table_hash' => hash('sha256', $table),
                'snapshot_hash' => hash('sha256', 'immutable-a'),
                'position' => 1,
            ])->sole();
            $outcome = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->sole();
            expect((int) $outcome->position)->toBe(1)
                ->and($outcome->reason)->toBe($reason)
                ->and($outcome->target_id)->toBeNull()
                ->and($outcome->key_hash)->toBeNull()
                ->and($outcome->rejected_key_hash)->toBeNull()
                ->and($outcome->fingerprint)->toBeNull();
        }
        $this->assertDatabaseCount('historical_user_identities', 0);
        $this->assertSame($before, identityAccessState());
    }
});

it('isolates confirmed synthetic source identities and preserves the accepted target on replay and conflict', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $tenant->token();
    $before = identityAccessState();

    // Position 12 is confirmed only for this synthetic installation layout.
    $key = new UserIdPosition(12);
    $row = array_fill(0, 80, 'private-fixture');
    $row[0] = 491;
    $row[11] = '00072';
    $rows = ['plenty_user' => [$row]];
    $run = fn () => IdentityUsersImportFixture::import($tenant, $rows, 'first', $key);
    expect($run()['plenty_user'])->toBe(1);
    $target = DB::table('historical_user_identities')->sole();
    expect($target->source_key)->toBe('72')->and($target->source_system)->toBe('fixture-source');
    $accepted = DB::table('import_outcomes')->where('target_id', $target->id)->sole();
    expect($accepted->key_hash)->toBe(hash('sha256', '72'))->and($accepted->fingerprint)->not->toBeNull();
    expect($run()['plenty_user'])->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);

    $changed = $row;
    $changed[40] = 'changed-fixture';
    $missing = $row;
    $missing[11] = 'unusable';
    $later = ['plenty_user' => [$row, $changed, $missing, array_slice($row, 1)]];
    for ($runNumber = 0; $runNumber < 2; $runNumber++) {
        expect(IdentityUsersImportFixture::import($tenant, $later, 'second', $key)['plenty_user'])->toBe(4);
        $this->assertDatabaseCount('historical_user_identities', 1);
        $this->assertDatabaseCount('import_outcomes', 5);
        $this->assertDatabaseHas('import_outcomes', [
            'id' => $accepted->id, 'target_id' => $target->id, 'fingerprint' => $accepted->fingerprint,
        ]);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row', 'position' => 2, 'conflicting_key_hash' => $accepted->key_hash]);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'missing_key', 'position' => 3]);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unknown_shape', 'position' => 4]);
    }

    IdentityUsersImportFixture::import($other, $rows, 'first', $key);
    IdentityUsersImportFixture::import($tenant, $rows, 'first', $key, 'another-source');
    $this->assertDatabaseCount('historical_user_identities', 3);
    $this->assertDatabaseHas('historical_user_identities', ['tenant_id' => $other->tenant->id, 'source_key' => '72']);
    $this->assertSame($before, identityAccessState());
});

it('records each private occurrence and distinguishes a malformed excluded row', function (): void {
    $tenant = IdentityFixture::create();
    $row = array_fill(0, 8, 'private-fixture');
    $rows = ['plenty_authorized_users' => [$row, array_slice($row, 1), $row]];
    expect(IdentityUsersImportFixture::import($tenant, $rows, 'immutable-b')['plenty_authorized_users'])->toBe(3);
    expect(DB::table('import_outcomes')->orderBy('position')->pluck('reason')->all())
        ->toBe(['private_source_only', 'unknown_shape', 'private_source_only']);
});

it('finds the same accepted user in both snapshots with one historical target', function (): void {
    $tenant = IdentityFixture::create();
    $row = array_fill(0, 80, null);
    $row[0] = 71;
    $rows = ['plenty_user' => [$row]];
    $key = new UserIdPosition(1);

    expect(IdentityUsersImportFixture::import($tenant, $rows, 'confirmed-a', $key)['plenty_user'])->toBe(1);
    $target = DB::table('historical_user_identities')->sole()->id;
    expect(IdentityUsersImportFixture::import($tenant, $rows, 'confirmed-b', $key)['plenty_user'])->toBe(1);

    $lookup = fn (string $snapshot): bool => app(TenantContext::class)->run($tenant->tenant->id, fn (): bool => app(HistoricalRows::class)
        ->wasAcceptedInSnapshot('fixture-source', 'plenty_user', $snapshot, '71'));
    expect($lookup('confirmed-a'))->toBeTrue()
        ->and($lookup('confirmed-b'))->toBeTrue()
        ->and($lookup('absent'))->toBeFalse()
        ->and(DB::table('historical_user_identities')->sole()->id)->toBe($target);
    $this->assertDatabaseCount('import_outcomes', 2);
    $this->assertDatabaseHas('import_outcomes', ['key_hash' => hash('sha256', '71'), 'target_id' => $target]);
});

it('rolls back a failed identity write together with its mapping and resumes at its origin', function (): void {
    $tenant = IdentityFixture::create();
    $key = new UserIdPosition(2);
    $row = array_fill(0, 80, null);
    $row[1] = 83;
    $run = fn () => IdentityUsersImportFixture::import($tenant, ['plenty_user' => [$row]], 'interrupted', $key);
    $interrupt = true;
    HistoricalUserIdentity::created(function () use (&$interrupt): void {
        if ($interrupt) {
            throw new RuntimeException('fixture interruption');
        }
    });
    expect($run)->toThrow(RuntimeException::class, 'fixture interruption');
    $this->assertDatabaseCount('historical_user_identities', 0);
    $this->assertDatabaseCount('import_outcomes', 0);
    $this->assertDatabaseHas('import_checkpoints', ['tenant_id' => $tenant->tenant->id, 'position' => 0]);

    $interrupt = false;
    expect($run()['plenty_user'])->toBe(1);
    $this->assertDatabaseCount('historical_user_identities', 1);
    $this->assertDatabaseCount('import_outcomes', 1);
});

it('requires a tenant context and a complete set of readers before opening a stream', function (): void {
    $tenant = IdentityFixture::create();
    $readers = IdentityUsersImportFixture::readers([]);
    unset($readers['plenty_authorized_users']);
    $run = fn () => app(ImportIdentityUsers::class)->execute('fixture-source', 'fixture-input', $readers);
    expect($run)->toThrow(LogicException::class, 'A tenant context is required.');
    expect(fn () => app(TenantContext::class)->run($tenant->tenant->id, $run))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('import_checkpoints', 0);
});
