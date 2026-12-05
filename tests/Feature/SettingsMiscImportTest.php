<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsMisc\Application\ImportMiscSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

function miscSettingsRows(): array
{
    return [
        'plenty_todo' => [
            [71, 2, 3, 4, 5, 'Synthetic task', 'Potential reminder', '2030-01-01 09:00:00', null, null, null, null, 'Unverified'],
            [72, 2, 3, 4, 5, 'Short task', 'Potential reminder', '2030-01-02 09:00:00', null, null, null, null],
        ],
        'plenty_todo_fulltext' => [[71, 'Synthetic legacy search text']],
        'plenty_base_settings' => [[1, 'fixture-label', 2, 'base candidate', 'withheld']],
        'plenty_integer' => [['fixture-label', 101], ['fixture-label', 202], ['fixture-label', 101]],
        'plenty_string' => [['fixture-label', 'string candidate']],
        'plenty_text' => [['fixture-label', 'text candidate', 'third position']],
        'plenty_text_utf8' => [['fixture-label', 'UTF-8 candidate', 1]],
    ];
}

function miscSettingsReaders(array $rows): array
{
    return array_map(fn (array $table): Closure => fn (int $offset): array => array_slice($table, $offset), $rows);
}

function importMiscSettings(IdentityFixture $identity, array $readers): array
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(ImportMiscSettings::class)->execute('fixture-installation-a', 'fixture-snapshot', $readers),
    );
}

it('reconciles all seven streams without projecting unresolved tasks or choosing a catalog candidate', function (): void {
    Queue::fake();
    Notification::fake();

    $tenant = IdentityFixture::create();
    TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows());
    $targets = DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->pluck('target_id')->all();
    expect($targets)->toHaveCount(5);

    $rows = miscSettingsRows();
    $readers = miscSettingsReaders($rows);
    $counts = array_map('count', $rows);
    $expected = [
        'plenty_todo' => ['pending_task_mapping', 'unknown_shape'],
        'plenty_todo_fulltext' => ['rebuild_task_search_index'],
        'plenty_base_settings' => ['pending_legacy_settings_mapping'],
        'plenty_integer' => ['source_only_unresolved', 'source_only_unresolved', 'source_only_unresolved'],
        'plenty_string' => ['source_only_unresolved'],
        'plenty_text' => ['source_only_unresolved'],
        'plenty_text_utf8' => ['source_only_unresolved'],
    ];

    for ($run = 0; $run < 2; $run++) {
        expect(importMiscSettings($tenant, $readers))->toBe($counts);
        foreach ($expected as $table => $reasons) {
            $sourceHash = hash('sha256', serialize(['fixture-installation-a', $table]));
            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $tenant->tenant->id,
                'source_hash' => $sourceHash,
                'source_table_hash' => hash('sha256', $table),
                'snapshot_hash' => hash('sha256', 'fixture-snapshot'),
            ])->sole();
            $outcomes = DB::table('import_outcomes')->where([
                'checkpoint_id' => $checkpoint->id,
                'tenant_id' => $tenant->tenant->id,
                'source_hash' => $sourceHash,
            ])->orderBy('position')->get();

            expect((int) $checkpoint->position)->toBe($counts[$table])
                ->and($outcomes->pluck('position')->map(fn ($position): int => (int) $position)->all())->toBe(range(1, $counts[$table]))
                ->and($outcomes->pluck('reason')->all())->toBe($reasons);
            foreach ($outcomes as $outcome) {
                expect($outcome->target_id)->toBeNull()
                    ->and($outcome->key_hash)->toBeNull()
                    ->and($outcome->rejected_key_hash)->toBeNull()
                    ->and($outcome->fingerprint)->toBeNull();
            }
        }
        $this->assertDatabaseCount('import_checkpoints', 10);
        $this->assertDatabaseCount('import_outcomes', count($targets) + array_sum($counts));
        expect(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->pluck('target_id')->all())->toBe($targets);
        $this->assertDatabaseCount('stores', 2);
        $this->assertDatabaseCount('warehouses', 1);
        $this->assertDatabaseCount('accounting_locations', 2);
        $this->assertDatabaseCount('historical_user_identities', 0);
        $this->assertDatabaseCount('reference_outbox', 0);
    }

    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('resumes an interrupted stream by tenant and preserves each original row ordinal', function (): void {
    $first = IdentityFixture::create();
    $second = IdentityFixture::create();
    $rows = miscSettingsRows();
    $readers = miscSettingsReaders($rows);
    $interrupted = $readers;
    $interrupted['plenty_todo'] = function (int $offset) use ($rows): Generator {
        expect($offset)->toBe(0);
        yield $rows['plenty_todo'][0];
        throw new RuntimeException('Synthetic reader interruption');
    };

    expect(fn () => importMiscSettings($first, $interrupted))->toThrow(RuntimeException::class, 'Synthetic reader interruption');
    $this->assertDatabaseCount('import_checkpoints', 1);
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseHas('import_checkpoints', ['tenant_id' => $first->tenant->id, 'position' => 1]);

    $counts = array_map('count', $rows);
    expect(importMiscSettings($second, $readers))->toBe($counts);
    $readers['plenty_todo'] = function (int $offset) use ($rows): array {
        expect($offset)->toBe(1);

        return array_slice($rows['plenty_todo'], $offset);
    };
    expect(importMiscSettings($first, $readers))->toBe($counts);
    $this->assertDatabaseCount('import_checkpoints', 14);
    foreach ([$first, $second] as $identity) {
        $tenantId = $identity->tenant->id;
        $checkpoint = DB::table('import_checkpoints')->where([
            'tenant_id' => $tenantId,
            'source_table_hash' => hash('sha256', 'plenty_todo'),
        ])->sole();
        $outcomes = DB::table('import_outcomes')->where('tenant_id', $tenantId);
        expect((int) $checkpoint->position)->toBe(2)
            ->and($outcomes->count())->toBe(array_sum($counts))
            ->and($outcomes->where('checkpoint_id', $checkpoint->id)->orderBy('position')->pluck('reason')->all())
            ->toBe(['pending_task_mapping', 'unknown_shape']);
    }
});

it('validates tenant context and the complete reader set before writing provenance', function (): void {
    $tenant = IdentityFixture::create();
    $readers = miscSettingsReaders(miscSettingsRows());
    unset($readers['plenty_text_utf8']);
    $run = fn (): array => app(ImportMiscSettings::class)->execute('fixture-installation-a', 'fixture-snapshot', $readers);

    expect($run)->toThrow(LogicException::class, 'A tenant context is required.');
    expect(fn () => importMiscSettings($tenant, $readers))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('import_checkpoints', 0);
});

it('requires residual settings to roll back before core provenance and leaves other streams intact', function (): void {
    $tenant = IdentityFixture::create();
    $rows = miscSettingsRows();
    $readers = miscSettingsReaders($rows);
    importMiscSettings($tenant, $readers);

    $provenance = require app_path('Modules/Import/Database/Migrations/2026_01_01_000005_track_import_checkpoint_source_tables.php');
    $this->assertDatabaseCount('import_checkpoints', 7);
    expect($provenance->down(...))->toThrow(LogicException::class, 'dependent target module');

    TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows());
    $migration = require app_path('Modules/SettingsMisc/Database/Migrations/2026_01_01_000014_register_settings_misc_import.php');
    $migration->down();
    $this->assertDatabaseCount('import_checkpoints', 3);
    $this->assertDatabaseCount('import_outcomes', 5);
    expect(DB::table('import_outcomes')->whereNotNull('target_id')->count())->toBe(5);

    $migration->up();
    expect(importMiscSettings($tenant, $readers))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('import_checkpoints', 10);
    $this->assertDatabaseCount('import_outcomes', 5 + array_sum(array_map('count', $rows)));
});
