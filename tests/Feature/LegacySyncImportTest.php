<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsSettings\Application\ImportChannelSettings;
use App\Modules\Import\Models\ImportCheckpoint;
use App\Modules\LegacySync\Application\ApprovedLegacySyncAssignments;
use App\Modules\LegacySync\Application\RestoreLegacySync;
use App\Modules\LegacySync\Domain\ConfirmedLegacySyncMapping;
use App\Modules\LegacySync\Domain\LegacySyncRow;
use App\Modules\LegacySync\Domain\LegacySyncTable;
use App\Modules\LegacySync\Models\LegacySyncDefinition;
use App\Modules\LegacySync\Models\LegacySyncRetainedRow;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\IdentityFixture;

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('s', 32))]);
});

/** These fixture positions have no relationship to confirmed upstream positions. */
function legacySyncFixtureRows(): array
{
    $widths = [
        'plenty_elastic_sync_sync' => 8,
        'plenty_elastic_sync_option' => 7,
        'plenty_elastic_sync_mapping' => 7,
        'plenty_elastic_sync_mapping_row' => 11,
        'plenty_elastic_sync_mapping_filter' => 8,
        'plenty_elastic_sync_matching' => 7,
        'plenty_elastic_sync_reports' => 14,
        'plenty_elastic_sync_report_options' => 7,
        'plenty_elastic_sync_schedule_cron_starting' => 5,
    ];

    return array_map(fn (int $width): array => [
        new LegacySyncRow(
            ['Synthetic label', 1, 'withheld fixture value', ...array_fill(0, $width - 3, null)],
            ['shop' => ['shop-fixture'], 'warehouse' => ['warehouse-fixture'], 'accounting_location' => ['location-fixture']],
        ),
    ], $widths);
}

function legacySyncFixtureMappings(): array
{
    $mappings = [];
    foreach (array_slice(array_keys(legacySyncFixtureRows()), 0, 6) as $table) {
        $mappings[$table] = new ConfirmedLegacySyncMapping(LegacySyncTable::from($table), 2, ['label' => 1], ['1']);
    }

    return $mappings;
}

function legacySyncFixtureAssignments(string $tenant): array
{
    return [
        'shop' => ['shop-fixture' => [$tenant]],
        'warehouse' => ['warehouse-fixture' => [$tenant]],
        'accounting_location' => ['location-fixture' => [$tenant]],
    ];
}

function restoreLegacySync(IdentityFixture $identity, string $snapshot, array $rows, array $mappings = [], ?array $assignments = null): array
{
    $readers = array_map(fn (array $table): Closure => fn (int $offset): array => array_slice($table, $offset), $rows);

    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(RestoreLegacySync::class)->execute(
            'legacy-sync-fixture',
            $snapshot,
            new ApprovedLegacySyncAssignments($assignments ?? legacySyncFixtureAssignments($identity->tenant->id)),
            $readers,
            $mappings,
        ),
    );
}

function legacySyncProgress(IdentityFixture $identity, string $snapshot, string $table): array
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(HistoricalSnapshotProgress::class)->committedProgress('legacy-sync-fixture', $table, $snapshot),
    );
}

it('reconciles all nine table dispositions and preserves disabled identities on replay', function (): void {
    Queue::fake();
    Notification::fake();
    $scheduledBefore = app(Schedule::class)->events();
    $tenant = IdentityFixture::create();
    $rows = legacySyncFixtureRows();
    $mappings = legacySyncFixtureMappings();

    expect(restoreLegacySync($tenant, 'initial', $rows, $mappings))->toBe(array_map('count', $rows));
    expect(DB::table('legacy_sync_definitions')->orderBy('source_table')->pluck('source_table')->all())
        ->toBe(collect(array_keys($mappings))->sort()->values()->all());
    $this->assertDatabaseCount('legacy_sync_retained_rows', 9);
    $this->assertDatabaseCount('import_outcomes', 9);
    foreach ($rows as $name => [$row]) {
        $retained = app(TenantContext::class)->run($tenant->tenant->id, fn () => LegacySyncRetainedRow::query()->where('source_table', $name)->sole());
        expect($retained->position)->toEqual(1)
            ->and($retained->positional_payload)->toBe(serialize($row->positions))
            ->and($retained->getRawOriginal('positional_payload'))->not->toContain('withheld fixture value');

        $reason = match ($name) {
            'plenty_elastic_sync_reports', 'plenty_elastic_sync_report_options' => 'legacy_sync_report_archive',
            'plenty_elastic_sync_schedule_cron_starting' => 'legacy_sync_schedule_archive',
            default => null,
        };
        expect(legacySyncProgress($tenant, 'initial', $name)['outcomes'])->toBe([['reason' => $reason, 'count' => 1]]);
    }

    $targets = app(TenantContext::class)->run(
        $tenant->tenant->id,
        fn () => LegacySyncDefinition::query()->orderBy('id')->get()->map(fn ($row) => $row->only(['id', 'key_hash', 'fields', 'enabled']))->all(),
    );
    foreach ($targets as $target) {
        expect($target['enabled'])->toBeFalse()
            ->and($target['key_hash'])->toBe(hash('sha256', '1'))
            ->and($target['fields'])->toBe(['label' => 'Synthetic label']);
    }
    $accepted = DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('target_id')->get(['key_hash', 'target_id'])->all();
    expect(array_column($accepted, 'target_id'))->toBe(array_column($targets, 'id'));

    $sync = LegacySyncTable::Sync->value;
    $original = $rows[$sync][0];
    $changed = $original->positions;
    $changed[2] = 'Changed unresolved fixture value';
    $rows[$sync] = [$original, $original, new LegacySyncRow($changed, $original->subjects)];
    // Removing creation eligibility still preserves comparison against existing identities.
    $mappings[$sync] = new ConfirmedLegacySyncMapping(LegacySyncTable::Sync, 2, ['label' => 1], []);
    $counts = array_map('count', $rows);
    for ($run = 0; $run < 2; $run++) {
        expect(restoreLegacySync($tenant, 'later', $rows, $mappings))->toBe($counts);
        foreach ($counts as $table => $count) {
            $progress = legacySyncProgress($tenant, 'later', $table);
            expect($progress['position'])->toBe($count)
                ->and(array_sum(array_column($progress['outcomes'], 'count')))->toBe($count);
        }
    }

    $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row', 'conflicting_key_hash' => hash('sha256', '1'), 'position' => 3]);
    expect(DB::table('import_outcomes')->where('replayed_key_hash', hash('sha256', '1'))->count())->toBe(7)
        ->and(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('target_id')->get(['key_hash', 'target_id'])->all())->toEqual($accepted);
    expect(app(TenantContext::class)->run(
        $tenant->tenant->id,
        fn () => LegacySyncDefinition::query()->orderBy('id')->get()->map(fn ($row) => $row->only(['id', 'key_hash', 'fields', 'enabled']))->all(),
    ))->toBe($targets);
    $this->assertDatabaseCount('legacy_sync_definitions', 6);
    $this->assertDatabaseCount('legacy_sync_retained_rows', 20);
    $this->assertDatabaseCount('import_outcomes', 20);
    $this->assertDatabaseCount('reference_outbox', 0);
    expect(app(Schedule::class)->events())->toBe($scheduledBefore);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('retains unresolved translation rows and records a malformed occurrence', function (): void {
    $tenant = IdentityFixture::create();
    $rows = legacySyncFixtureRows();
    $rows['plenty_elastic_sync_reports'][] = new LegacySyncRow([1], []);
    expect(restoreLegacySync($tenant, 'unmapped', $rows))->toBe(array_map('count', $rows));

    foreach (array_keys(legacySyncFixtureMappings()) as $table) {
        expect(legacySyncProgress($tenant, 'unmapped', $table)['outcomes'])
            ->toBe([['reason' => 'pending_legacy_sync_mapping', 'count' => 1]]);
    }
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unknown_shape', 'position' => 2]);
    $this->assertDatabaseCount('legacy_sync_definitions', 0);
    $this->assertDatabaseCount('legacy_sync_retained_rows', 9);
    $this->assertDatabaseCount('import_outcomes', 10);
});

it('preserves Legacy Sync and channel settings dispositions on the same tenant replay', function (): void {
    $tenant = IdentityFixture::create();
    $snapshot = 'shared-disposition-fixture';
    $legacyRows = legacySyncFixtureRows();
    $channelReaders = array_fill_keys(array_keys(ImportChannelSettings::TABLES), fn (): array => []);
    $channelReaders['plenty_channel_statuses'] = fn (int $offset): array => array_slice([array_fill(0, 10, null)], $offset);

    for ($run = 0; $run < 2; $run++) {
        expect(restoreLegacySync($tenant, $snapshot, $legacyRows))->toBe(array_map('count', $legacyRows));
        $channelCounts = app(TenantContext::class)->run(
            $tenant->tenant->id,
            fn (): array => app(ImportChannelSettings::class)->execute('legacy-sync-fixture', $snapshot, $channelReaders),
        );
        expect($channelCounts['plenty_channel_statuses'])->toBe(1);
    }

    $this->assertDatabaseCount('import_outcomes', 10);
    foreach ([
        'pending_legacy_sync_mapping' => 6,
        'legacy_sync_report_archive' => 2,
        'legacy_sync_schedule_archive' => 1,
        'archive_runtime_status' => 1,
    ] as $reason => $count) {
        expect(DB::table('import_outcomes')->where([
            'tenant_id' => $tenant->tenant->id,
            'position' => 1,
            'reason' => $reason,
        ])->whereNull('target_id')->count())->toBe($count);
    }
});

it('quarantines missing ambiguous and foreign subjects per row before storing payloads', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $tenantId = $tenant->tenant->id;
    $otherId = $other->tenant->id;
    $sync = LegacySyncTable::Sync->value;
    $schedule = LegacySyncTable::Schedule->value;
    $fixture = legacySyncFixtureRows();
    $rows = array_fill_keys(array_keys($fixture), []);
    $assignments = legacySyncFixtureAssignments($tenantId);
    $assignments['shop']['other-shop'] = [$otherId];
    $assignments['warehouse']['ambiguous'] = [$tenantId, $otherId];
    $assignments['accounting_location']['foreign'] = [$otherId];
    $valid = $fixture[$sync][0];

    $rows[$sync] = [
        new LegacySyncRow($valid->positions, []),
        new LegacySyncRow($valid->positions, ['shop' => ['shop-fixture'], 'accounting_location' => ['unknown']]),
        new LegacySyncRow($valid->positions, ['warehouse' => ['ambiguous']]),
        new LegacySyncRow($valid->positions, ['accounting_location' => ['foreign']]),
        $valid,
    ];
    $rows[$schedule] = [new LegacySyncRow($fixture[$schedule][0]->positions, ['warehouse' => ['ambiguous']])];
    expect(restoreLegacySync($tenant, 'assignment', $rows, legacySyncFixtureMappings(), $assignments))->toBe(array_map('count', $rows));
    foreach ([1 => 'missing_assignment', 2 => 'missing_assignment', 3 => 'ambiguous_assignment', 4 => 'tenant_mismatch'] as $position => $reason) {
        $this->assertDatabaseHas('import_outcomes', ['position' => $position, 'reason' => $reason, 'target_id' => null]);
    }
    expect(legacySyncProgress($tenant, 'assignment', $schedule)['outcomes'])->toBe([['reason' => 'ambiguous_assignment', 'count' => 1]]);
    $this->assertDatabaseHas('legacy_sync_retained_rows', ['tenant_id' => $tenantId, 'source_table' => $sync, 'position' => 5]);
    $this->assertDatabaseCount('legacy_sync_retained_rows', 1);
    $this->assertDatabaseCount('legacy_sync_definitions', 1);

    $rows[$sync] = [new LegacySyncRow($valid->positions, ['shop' => ['other-shop']])];
    $rows[$schedule] = [];
    restoreLegacySync($other, 'assignment', $rows, legacySyncFixtureMappings(), $assignments);
    $this->assertDatabaseHas('legacy_sync_definitions', ['tenant_id' => $otherId, 'key_hash' => hash('sha256', '1')]);
    $this->assertDatabaseCount('legacy_sync_definitions', 2);
    foreach ([$tenantId, $otherId] as $owner) {
        expect(app(TenantContext::class)->run($owner, fn () => LegacySyncDefinition::query()->sole()->tenant_id))->toBe($owner);
    }
});

it('records assignment failures for recognized mapped rows without a usable key', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $sync = LegacySyncTable::Sync->value;
    $fixture = legacySyncFixtureRows();
    $rows = array_fill_keys(array_keys($fixture), []);
    $positions = $fixture[$sync][0]->positions;
    $positions[1] = null;
    $assignments = legacySyncFixtureAssignments($tenant->tenant->id);
    $assignments['warehouse']['ambiguous'] = [$tenant->tenant->id, $other->tenant->id];
    $rows[$sync] = [
        new LegacySyncRow($positions, []),
        new LegacySyncRow($positions, ['warehouse' => ['ambiguous']]),
        new LegacySyncRow($positions, ['shop' => ['shop-fixture']]),
        new LegacySyncRow([1], []),
    ];

    expect(restoreLegacySync($tenant, 'missing-key', $rows, legacySyncFixtureMappings(), $assignments))->toBe(array_map('count', $rows));
    expect(legacySyncProgress($tenant, 'missing-key', $sync)['position'])->toBe(4);
    foreach ([1 => 'missing_assignment', 2 => 'ambiguous_assignment', 3 => 'missing_key', 4 => 'unknown_shape'] as $position => $reason) {
        $this->assertDatabaseHas('import_outcomes', ['position' => $position, 'reason' => $reason, 'target_id' => null]);
    }
    $this->assertDatabaseCount('import_outcomes', 4);
    $this->assertDatabaseHas('legacy_sync_retained_rows', ['source_table' => $sync, 'position' => 3]);
    $this->assertDatabaseCount('legacy_sync_retained_rows', 1);
    $this->assertDatabaseCount('legacy_sync_definitions', 0);
});

it('refuses changed snapshot assignments or mappings before opening readers', function (): void {
    $tenant = IdentityFixture::create();
    $rows = legacySyncFixtureRows();
    $mappings = legacySyncFixtureMappings();
    $assignments = legacySyncFixtureAssignments($tenant->tenant->id);
    restoreLegacySync($tenant, 'bound', $rows, $mappings, $assignments);

    $readers = array_fill_keys(array_keys($rows), fn (): never => throw new RuntimeException('Unexpected reader'));
    $retry = fn (array $approved, array $rules) => app(TenantContext::class)->run(
        $tenant->tenant->id,
        fn () => app(RestoreLegacySync::class)->execute('legacy-sync-fixture', 'bound', new ApprovedLegacySyncAssignments($approved), $readers, $rules),
    );

    expect(fn () => $retry([], $mappings))->toThrow(InvalidArgumentException::class, 'The legacy sync snapshot assignment or mappings changed.')
        ->and(fn () => $retry($assignments, []))->toThrow(InvalidArgumentException::class, 'The legacy sync snapshot assignment or mappings changed.');
    $this->assertDatabaseCount('import_outcomes', 9);
});

it('rolls back a retained row and target with a failed checkpoint and resumes after the prior row', function (): void {
    $tenant = IdentityFixture::create();
    $table = LegacySyncTable::Sync;
    $fixture = legacySyncFixtureRows();
    $rows = array_fill_keys(array_keys($fixture), []);
    $first = $fixture[$table->value][0];
    $second = $first->positions;
    $second[1] = 2;
    $rows[$table->value] = [$first, new LegacySyncRow($second, $first->subjects)];
    $mapping = [$table->value => new ConfirmedLegacySyncMapping($table, 2, ['label' => 1], ['1', '2'])];
    $armed = true;
    ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed): void {
        if ($armed && (int) $checkpoint->position === 2) {
            $armed = false;
            throw new RuntimeException('Synthetic checkpoint interruption');
        }
    });

    expect(fn () => restoreLegacySync($tenant, 'interrupted', $rows, $mapping))
        ->toThrow(RuntimeException::class, 'Synthetic checkpoint interruption');
    $this->assertDatabaseCount('legacy_sync_retained_rows', 1);
    $this->assertDatabaseCount('legacy_sync_definitions', 1);
    $this->assertDatabaseCount('import_outcomes', 1);
    expect(legacySyncProgress($tenant, 'interrupted', $table->value)['position'])->toBe(1);

    expect(restoreLegacySync($tenant, 'interrupted', $rows, $mapping))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('legacy_sync_retained_rows', 2);
    $this->assertDatabaseCount('legacy_sync_definitions', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
});

it('registers no public route for legacy sync', function (): void {
    $routesBefore = iterator_to_array(Route::getRoutes());
    require app_path('Modules/LegacySync/Http/routes.php');
    expect(iterator_to_array(Route::getRoutes()))->toBe($routesBefore);
    foreach ($routesBefore as $route) {
        expect($route->getActionName())->not->toContain('App\\Modules\\LegacySync\\');
        expect($route->uri())->not->toMatch('~legacy[-_/]?sync|elastic[-_/]?sync~i');
    }
});
