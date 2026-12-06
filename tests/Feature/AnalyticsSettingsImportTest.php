<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\AnalyticsSettings\Application\ImportAnalyticsSettings;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

function importAnalyticsSettings(IdentityFixture $identity, callable $reader, string $snapshot = 'fixture-snapshot'): int
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): int => app(ImportAnalyticsSettings::class)->execute('fixture-installation-a', $snapshot, $reader),
    );
}

function analyticsSettingsCheckpoint(IdentityFixture $identity, string $snapshot = 'fixture-snapshot'): object
{
    return DB::table('import_checkpoints')->where([
        'tenant_id' => $identity->tenant->id,
        'source_hash' => hash('sha256', serialize(['fixture-installation-a', 'plenty_statistic_config'])),
        'source_table_hash' => hash('sha256', 'plenty_statistic_config'),
        'snapshot_hash' => hash('sha256', $snapshot),
    ])->sole();
}

it('stages each recognized occurrence disabled and replays without changing provenance or tenant identities', function (): void {
    $tenant = IdentityFixture::create();
    TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows());
    $targets = DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->pluck('target_id')->all();
    expect($targets)->toHaveCount(5);

    Queue::fake();
    Notification::fake();
    $recognized = [71, 'Synthetic metric label', 'Synthetic report settings', 72];
    $rows = [$recognized, $recognized, [71, 'short'], [71, 'label', 'settings', '72'], 'not positional'];
    $offsets = [];
    $reader = function (int $offset) use ($rows, &$offsets): array {
        $offsets[] = $offset;

        return array_slice($rows, $offset);
    };

    for ($run = 0; $run < 2; $run++) {
        expect(importAnalyticsSettings($tenant, $reader))->toBe(5);
        $checkpoint = analyticsSettingsCheckpoint($tenant);
        $outcomes = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();

        expect((int) $checkpoint->position)->toBe(5)
            ->and($outcomes->pluck('position')->map(fn ($position): int => (int) $position)->all())->toBe(range(1, 5))
            ->and($outcomes->pluck('reason')->all())->toBe([
                'analytics_config_disabled',
                'analytics_config_disabled',
                'unknown_shape',
                'unknown_shape',
                'unknown_shape',
            ]);

        foreach ($outcomes as $outcome) {
            expect($outcome->tenant_id)->toBe($tenant->tenant->id)
                ->and($outcome->source_hash)->toBe($checkpoint->source_hash)
                ->and($outcome->target_id)->toBeNull()
                ->and($outcome->key_hash)->toBeNull()
                ->and($outcome->rejected_key_hash)->toBeNull()
                ->and($outcome->fingerprint)->toBeNull();
        }

        $this->assertDatabaseCount('import_checkpoints', 4);
        $this->assertDatabaseCount('import_outcomes', 10);
        $this->assertDatabaseCount('stores', 2);
        $this->assertDatabaseCount('warehouses', 1);
        $this->assertDatabaseCount('accounting_locations', 2);
        expect(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->pluck('target_id')->all())->toBe($targets);
    }

    expect($offsets)->toBe([0, 5]);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('resumes an interrupted stream by tenant and rolls back an outcome when its checkpoint update fails', function (): void {
    $first = IdentityFixture::create();
    $second = IdentityFixture::create();
    $reader = function (int $offset): Generator {
        expect($offset)->toBe(0);
        yield [71, 'synthetic metric', 'synthetic settings', 72];
        throw new RuntimeException('Synthetic reader interruption');
    };

    expect(fn () => importAnalyticsSettings($first, $reader))->toThrow(RuntimeException::class, 'Synthetic reader interruption');
    $firstCheckpoint = analyticsSettingsCheckpoint($first);
    expect((int) $firstCheckpoint->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);

    expect(importAnalyticsSettings($second, function (int $offset): array {
        expect($offset)->toBe(0);

        return [null];
    }))->toBe(1);
    $secondCheckpoint = analyticsSettingsCheckpoint($second);
    expect($secondCheckpoint->id)->not->toBe($firstCheckpoint->id);

    $interrupt = true;
    Event::listen('eloquent.updated: '.ImportCheckpoint::class, function (ImportCheckpoint $checkpoint) use (&$interrupt): void {
        if ($interrupt && $checkpoint->wasChanged('position')) {
            throw new RuntimeException('Synthetic checkpoint update failure');
        }
    });
    $remaining = function (int $offset): array {
        expect($offset)->toBe(1);

        return [[73, 'synthetic continuation', 'synthetic settings', 74]];
    };

    expect(fn () => importAnalyticsSettings($first, $remaining))->toThrow(RuntimeException::class, 'Synthetic checkpoint update failure');
    expect((int) analyticsSettingsCheckpoint($first)->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 2);

    $interrupt = false;
    expect(importAnalyticsSettings($first, $remaining))->toBe(2)
        ->and((int) analyticsSettingsCheckpoint($first)->position)->toBe(2);
    $this->assertDatabaseHas('import_outcomes', [
        'checkpoint_id' => $firstCheckpoint->id, 'tenant_id' => $first->tenant->id, 'position' => 2,
        'reason' => 'analytics_config_disabled',
    ]);
    $this->assertDatabaseHas('import_outcomes', [
        'checkpoint_id' => $secondCheckpoint->id, 'tenant_id' => $second->tenant->id, 'position' => 1,
        'reason' => 'unknown_shape',
    ]);
    $this->assertDatabaseCount('import_outcomes', 3);
});

it('keeps analytics staging independent of ownership quarantine and rolls back only its own stream', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $reader = fn (int $offset): array => array_slice([[71, 'synthetic label', 'synthetic settings', 72]], $offset);
    $scenarios = [
        'missing_assignment' => [],
        'ambiguous_assignment' => ['fixture-installation-a' => [$tenant->tenant->id, $other->tenant->id]],
    ];

    foreach ($scenarios as $snapshot => $assignments) {
        expect(importAnalyticsSettings($tenant, $reader, $snapshot))->toBe(1);
        TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows(), $snapshot, assignments: $assignments);
        $checkpoint = analyticsSettingsCheckpoint($tenant, $snapshot);
        $this->assertDatabaseHas('import_outcomes', [
            'checkpoint_id' => $checkpoint->id, 'position' => 1,
            'reason' => 'analytics_config_disabled', 'target_id' => null,
        ]);
        expect(DB::table('import_outcomes')->where('tenant_id', $tenant->tenant->id)->where('reason', $snapshot)->count())->toBe(5);
    }
    $this->assertDatabaseCount('stores', 0);
    $this->assertDatabaseCount('warehouses', 0);
    $this->assertDatabaseCount('accounting_locations', 0);

    $migration = require app_path('Modules/AnalyticsSettings/Database/Migrations/2026_01_01_000016_register_analytics_settings_import.php');
    $migration->down();
    $this->assertDatabaseCount('import_checkpoints', 6);
    $this->assertDatabaseCount('import_outcomes', 10);

    $migration->up();
    expect(importAnalyticsSettings($tenant, $reader, 'missing_assignment'))->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 11);
});

it('requires a tenant context and a nonblank source reference before opening a reader', function (): void {
    $tenant = IdentityFixture::create();
    $reader = fn () => throw new RuntimeException('The reader must stay closed');
    $import = app(ImportAnalyticsSettings::class);

    expect(fn () => $import->execute('fixture-installation-a', 'fixture-snapshot', $reader))
        ->toThrow(LogicException::class, 'A tenant context is required.');
    expect(fn () => importAnalyticsSettings($tenant, $reader, ' '))
        ->toThrow(InvalidArgumentException::class, 'A source installation and immutable snapshot identity are required.');
    $this->assertDatabaseCount('import_checkpoints', 0);
});
