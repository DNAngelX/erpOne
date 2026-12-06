<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeDefinitions\Application\RestoreExchangeDefinitions;
use App\Modules\ExchangeDefinitions\Domain\ConfirmedExchangeMapping;
use App\Modules\ExchangeDefinitions\Domain\ExchangeSourceTable;
use App\Modules\ExchangeDefinitions\Models\ExchangeRetainedRow;
use App\Modules\Import\Domain\RowFingerprint;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IdentityFixture;

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
});

/** These fixture positions have no relationship to confirmed upstream positions. */
function exchangeFixtureRows(): array
{
    return [
        'plenty_data_exchange_format' => [
            ['Synthetic format', 1, 'withheld format value', null, null, null, null, null, null],
            ['Local only', 2, null, null, null, null, null, null, null],
        ],
        'plenty_export' => [['Synthetic export', 1, 'withheld export value', null, null, null, null, null, null]],
        'plenty_export_output_params' => [['Synthetic parameter', 1, 21, null, null, null]],
        'plenty_export_filters' => [['Synthetic filter', 1, 22, null, null, null]],
        'plenty_export_format_settings' => [['Synthetic setting', 1, 23, null, null, null]],
        'plenty_api_filter' => [array_fill(0, 15, 'local fixture')],
    ];
}

function exchangeFixtureMappings(): array
{
    return [
        'plenty_data_exchange_format' => new ConfirmedExchangeMapping(ExchangeSourceTable::Format, 2, ['label' => 1], ['1']),
        'plenty_export' => new ConfirmedExchangeMapping(ExchangeSourceTable::Export, 2, ['label' => 1], ['1']),
        'plenty_export_output_params' => new ConfirmedExchangeMapping(ExchangeSourceTable::OutputParameter, 3, ['value' => 1], ['21'], 2),
        'plenty_export_filters' => new ConfirmedExchangeMapping(ExchangeSourceTable::Filter, 3, ['value' => 1], ['22', '42'], 2),
        'plenty_export_format_settings' => new ConfirmedExchangeMapping(ExchangeSourceTable::FormatSetting, 3, ['value' => 1], ['23'], 2),
    ];
}

function restoreExchange(IdentityFixture $identity, string $snapshot, array $rows, array $mappings, ?array $assignment = null): array
{
    $readers = array_map(fn (array $table): Closure => fn (int $offset): array => array_slice($table, $offset), $rows);

    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(RestoreExchangeDefinitions::class)->execute(
            'exchange-fixture',
            $snapshot,
            ['exchange-fixture' => $assignment ?? [$identity->tenant->id]],
            $readers,
            $mappings,
        ),
    );
}

function exchangeProgress(IdentityFixture $identity, string $snapshot, string $table): array
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(HistoricalSnapshotProgress::class)->committedProgress('exchange-fixture', $table, $snapshot),
    );
}

it('restores all six table dispositions and preserves disabled parents and children on replay', function (): void {
    Queue::fake();
    Notification::fake();
    $tenant = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $mappings = exchangeFixtureMappings();
    $counts = array_map('count', $rows);

    expect(restoreExchange($tenant, 'initial', $rows, $mappings))->toBe($counts);
    $this->assertDatabaseCount('exchange_definitions', 5);
    $this->assertDatabaseCount('exchange_retained_rows', 7);
    $this->assertDatabaseCount('import_outcomes', 7);
    $targets = DB::table('exchange_definitions')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    $exportId = DB::table('exchange_definitions')->where('source_table', 'plenty_export')->sole()->id;
    foreach (['plenty_export_output_params', 'plenty_export_filters', 'plenty_export_format_settings'] as $table) {
        $this->assertDatabaseHas('exchange_definitions', ['source_table' => $table, 'parent_id' => $exportId, 'enabled' => false]);
    }
    expect(DB::table('exchange_definitions')->where('enabled', true)->exists())->toBeFalse();
    expect(json_decode(DB::table('exchange_definitions')->where('source_table', 'plenty_export')->sole()->fields, true))
        ->toBe(['label' => 'Synthetic export']);

    $raw = DB::table('exchange_retained_rows')->where('source_table', 'plenty_export')->sole();
    expect($raw->positional_payload)->not->toContain('withheld export value');
    expect(app(TenantContext::class)->run(
        $tenant->tenant->id,
        fn (): string => ExchangeRetainedRow::query()->findOrFail($raw->id)->positional_payload,
    ))->toBe(serialize($rows['plenty_export'][0]));

    $later = $rows;
    $later['plenty_export'][] = $rows['plenty_export'][0];
    $later['plenty_export_filters'][0][0] = 'Changed fixture';
    $laterCounts = array_map('count', $later);
    for ($run = 0; $run < 2; $run++) {
        expect(restoreExchange($tenant, 'later', $later, $mappings))->toBe($laterCounts);
        foreach ($laterCounts as $table => $count) {
            $progress = exchangeProgress($tenant, 'later', $table);
            expect($progress['position'])->toBe($count)
                ->and(array_sum(array_column($progress['outcomes'], 'count')))->toBe($count);
        }
    }

    expect(exchangeProgress($tenant, 'later', 'plenty_export')['outcomes'])->toBe([['reason' => null, 'count' => 2]]);
    expect(exchangeProgress($tenant, 'later', 'plenty_export_filters')['outcomes'])->toBe([['reason' => 'changed_row', 'count' => 1]]);
    expect(exchangeProgress($tenant, 'later', 'plenty_api_filter')['outcomes'])->toBe([['reason' => 'inactive_api_filter', 'count' => 1]]);
    expect(DB::table('exchange_definitions')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all())->toBe($targets);
    $this->assertDatabaseCount('exchange_retained_rows', 15);
    $this->assertDatabaseCount('import_outcomes', 15);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('retains the unresolved tables locally when no mappings have been verified', function (): void {
    $tenant = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $rows['plenty_api_filter'][] = array_fill(0, 14, null);
    expect(restoreExchange($tenant, 'unmapped', $rows, []))->toBe(array_map('count', $rows));

    foreach ($rows as $table => $input) {
        if ($table !== 'plenty_api_filter') {
            expect(exchangeProgress($tenant, 'unmapped', $table)['outcomes'])
                ->toBe([['reason' => 'pending_exchange_mapping', 'count' => count($input)]]);
        }
    }
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'inactive_api_filter', 'target_id' => null]);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unknown_shape', 'target_id' => null]);
    $this->assertDatabaseCount('exchange_retained_rows', 7);
    $this->assertDatabaseCount('exchange_definitions', 0);

    expect(fn () => restoreExchange($tenant, 'unmapped', $rows, exchangeFixtureMappings()))
        ->toThrow(InvalidArgumentException::class, 'The exchange snapshot assignment or mappings changed.');
    $this->assertDatabaseCount('import_outcomes', 8);
});

it('records a changed fingerprint for an accepted key even when the new field is invalid', function (): void {
    $tenant = IdentityFixture::create();
    $table = ExchangeSourceTable::Format->value;
    $rows = array_fill_keys(array_keys(exchangeFixtureRows()), []);
    $original = ['Original', 1, null, null, null, null, null, null, null];
    $rows[$table] = [$original];
    $mapping = new ConfirmedExchangeMapping(ExchangeSourceTable::Format, 2, ['label' => 1], ['1', '2']);
    $mappings = [$table => $mapping];
    restoreExchange($tenant, 'valid', $rows, $mappings);
    $target = (array) DB::table('exchange_definitions')->sole();

    $changed = $original;
    $changed[0] = "\xFF";
    $new = $changed;
    $new[1] = 2;
    $rows[$table] = [$changed, $new];
    for ($run = 0; $run < 2; $run++) {
        expect(restoreExchange($tenant, 'invalid', $rows, $mappings))->toBe(array_map('count', $rows));
    }

    $this->assertDatabaseCount('import_outcomes', 3);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 1,
        'reason' => 'changed_row',
        'conflicting_key_hash' => hash('sha256', '1'),
        'fingerprint' => RowFingerprint::of([...$changed, $mapping->projectionHash()]),
    ]);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 2,
        'reason' => 'invalid_fields',
        'rejected_key_hash' => hash('sha256', '2'),
    ]);
    expect((array) DB::table('exchange_definitions')->sole())->toBe($target);
});

it('reconciles an accepted key even when a later allowlist excludes it', function (): void {
    $tenant = IdentityFixture::create();
    $table = ExchangeSourceTable::Format->value;
    $rows = array_fill_keys(array_keys(exchangeFixtureRows()), []);
    $original = ['Original', 1, null, null, null, null, null, null, null];
    $rows[$table] = [$original];
    restoreExchange($tenant, 'original', $rows, [
        $table => new ConfirmedExchangeMapping(ExchangeSourceTable::Format, 2, ['label' => 1], ['1', '2']),
    ]);
    $target = (array) DB::table('exchange_definitions')->sole();

    $changed = $original;
    $changed[0] = 'Changed';
    $excluded = $original;
    $excluded[1] = 3;
    $rows[$table] = [$changed, $original, $excluded];
    $mapping = new ConfirmedExchangeMapping(ExchangeSourceTable::Format, 2, ['label' => 1], ['2']);
    for ($run = 0; $run < 2; $run++) {
        expect(restoreExchange($tenant, 'narrowed', $rows, [$table => $mapping]))->toBe(array_map('count', $rows));
    }

    $this->assertDatabaseCount('import_outcomes', 4);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 1,
        'reason' => 'changed_row',
        'conflicting_key_hash' => hash('sha256', '1'),
        'fingerprint' => RowFingerprint::of([...$changed, $mapping->projectionHash()]),
    ]);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 2,
        'reason' => null,
        'replayed_key_hash' => hash('sha256', '1'),
    ]);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 3,
        'reason' => 'pending_exchange_mapping',
        'rejected_key_hash' => hash('sha256', '3'),
    ]);
    expect((array) DB::table('exchange_definitions')->sole())->toBe($target);
});

it('requires a currently allowlisted export to link a new child', function (): void {
    $tenant = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $mappings = exchangeFixtureMappings();
    restoreExchange($tenant, 'original', $rows, $mappings);

    $export = ExchangeSourceTable::Export->value;
    $filters = ExchangeSourceTable::Filter->value;
    $mappings[$export] = new ConfirmedExchangeMapping(ExchangeSourceTable::Export, 2, ['label' => 1], ['2']);
    $rows[$filters][] = ['New filter', 1, 42, null, null, null];
    restoreExchange($tenant, 'narrowed', $rows, $mappings);

    expect(exchangeProgress($tenant, 'narrowed', $export)['outcomes'])->toBe([['reason' => null, 'count' => 1]]);
    $this->assertDatabaseHas('import_outcomes', [
        'position' => 2,
        'reason' => 'unverified_export_parent',
        'rejected_key_hash' => hash('sha256', '42'),
    ]);
    expect(DB::table('exchange_definitions')->where('source_table', $filters)->count())->toBe(1);
});

it('quarantines missing, ambiguous and foreign assignments and rejects rebinding', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $mappings = exchangeFixtureMappings();

    foreach ([
        'missing_assignment' => [],
        'ambiguous_assignment' => [$tenant->tenant->id, $other->tenant->id],
        'tenant_mismatch' => [$other->tenant->id],
    ] as $reason => $assignment) {
        expect(restoreExchange($tenant, $reason, $rows, $mappings, $assignment))->toBe(array_map('count', $rows));
        foreach ($rows as $table => $input) {
            expect(exchangeProgress($tenant, $reason, $table)['outcomes'])->toBe([['reason' => $reason, 'count' => count($input)]]);
        }
    }

    $readers = array_fill_keys(array_keys($rows), fn (): never => throw new RuntimeException('Unexpected reader'));
    $run = fn () => app(TenantContext::class)->run(
        $tenant->tenant->id,
        fn () => app(RestoreExchangeDefinitions::class)->execute(
            'exchange-fixture', 'missing_assignment', ['exchange-fixture' => [$tenant->tenant->id]], $readers, $mappings,
        ),
    );
    expect($run)->toThrow(InvalidArgumentException::class, 'The exchange snapshot assignment or mappings changed.');
    $this->assertDatabaseCount('exchange_definitions', 0);
    $this->assertDatabaseCount('exchange_retained_rows', 0);
    $this->assertDatabaseCount('import_outcomes', 21);
});

it('does not link a new child to a foreign, historical-only or conflicting parent', function (): void {
    $owner = IdentityFixture::create();
    $other = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $mappings = exchangeFixtureMappings();
    restoreExchange($owner, 'first', $rows, $mappings);
    $originalFilters = DB::table('exchange_definitions')->where('source_table', 'plenty_export_filters')->pluck('id')->all();

    $withoutExport = $rows;
    $withoutExport['plenty_export'] = [];
    restoreExchange($other, 'first', $withoutExport, $mappings);
    expect(exchangeProgress($other, 'first', 'plenty_export_filters')['outcomes'])
        ->toBe([['reason' => 'unverified_export_parent', 'count' => 1]]);

    $withoutExport['plenty_export_filters'] = [['New filter', 1, 42, null, null, null]];
    restoreExchange($owner, 'omitted', $withoutExport, $mappings);
    expect(exchangeProgress($owner, 'omitted', 'plenty_export_filters')['outcomes'])
        ->toBe([['reason' => 'unverified_export_parent', 'count' => 1]]);

    $withoutExport['plenty_export'] = [...$rows['plenty_export'], ['Malformed export with known key', 1]];
    restoreExchange($owner, 'conflicting', $withoutExport, $mappings);
    expect(exchangeProgress($owner, 'conflicting', 'plenty_export_filters')['outcomes'])
        ->toBe([['reason' => 'unverified_export_parent', 'count' => 1]]);
    expect(DB::table('exchange_definitions')->where('source_table', 'plenty_export_filters')->pluck('id')->all())->toBe($originalFilters);
});

it('rolls back retained data and target if checkpoint persistence fails', function (): void {
    $tenant = IdentityFixture::create();
    $rows = exchangeFixtureRows();
    $mappings = exchangeFixtureMappings();
    $armed = true;
    ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed): void {
        if ($armed && $checkpoint->position === 1) {
            $armed = false;
            throw new RuntimeException('Synthetic checkpoint interruption');
        }
    });

    expect(fn () => restoreExchange($tenant, 'interrupted', $rows, $mappings))
        ->toThrow(RuntimeException::class, 'Synthetic checkpoint interruption');
    $this->assertDatabaseCount('exchange_retained_rows', 0);
    $this->assertDatabaseCount('exchange_definitions', 0);
    $this->assertDatabaseCount('import_outcomes', 0);
    expect(exchangeProgress($tenant, 'interrupted', 'plenty_data_exchange_format'))->toBe([
        'has_checkpoint' => true, 'position' => 0, 'outcomes' => [],
    ]);

    expect(restoreExchange($tenant, 'interrupted', $rows, $mappings))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('exchange_retained_rows', 7);
    $this->assertDatabaseCount('exchange_definitions', 5);
});
