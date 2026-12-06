<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ExchangeMonitoring\Application\ArchiveExchangeMonitoring;
use App\Modules\ExchangeMonitoring\Models\ArchivedMonitoringRow;
use App\Modules\Identity\Models\Tenant;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
});

function archiveMonitoring(string $tenant, string $snapshot, array $rows, ?array $assignment = null): array
{
    $readers = array_map(fn (array $table): Closure => fn (int $offset): array => array_slice($table, $offset), $rows);

    return app(TenantContext::class)->run(
        $tenant,
        fn (): array => app(ArchiveExchangeMonitoring::class)->execute(
            'monitoring-fixture',
            $snapshot,
            ['monitoring-fixture' => $assignment ?? [$tenant]],
            $readers,
        ),
    );
}

function monitoringProgress(string $tenant, string $snapshot, string $table): array
{
    return app(TenantContext::class)->run(
        $tenant,
        fn (): array => app(HistoricalSnapshotProgress::class)->committedProgress('monitoring-fixture', $table, $snapshot),
    );
}

it('archives every monitoring table and accounts for retry and repeat occurrences', function (string $table, int $width): void {
    Queue::fake();
    Notification::fake();
    $tenant = Tenant::factory()->create()->id;
    $row = array_pad([1, 'synthetic archive value', 0.125], $width, null);
    $input = [$table => [$row, array_slice($row, 1), $row]];

    expect(archiveMonitoring($tenant, 'initial', $input))->toBe([$table => 3]);
    $archive = DB::table('archived_monitoring_rows')->sole();
    expect((int) $archive->row_position)->toBe(1)
        ->and($archive->source_table)->toBe($table)
        ->and($archive->installation)->toBe('monitoring-fixture')
        ->and($archive->snapshot)->toBe('initial')
        ->and($archive->positional_payload)->not->toContain('synthetic archive value');

    app(TenantContext::class)->run($tenant, function () use ($archive, $row): void {
        $record = ArchivedMonitoringRow::query()->findOrFail($archive->id);
        $expected = $row;
        $expected[2] = [pack('E', $row[2])];
        expect(unserialize($record->positional_payload, ['allowed_classes' => false]))->toBe($expected)
            ->and($record->toArray())->not->toHaveKey('positional_payload');
    });

    expect(archiveMonitoring($tenant, 'initial', $input, [$tenant, $tenant]))->toBe([$table => 3]);
    expect(archiveMonitoring($tenant, 'later', [$table => [$row]]))->toBe([$table => 1]);
    expect(DB::table('archived_monitoring_rows')->sole()->id)->toBe($archive->id);
    $this->assertDatabaseCount('import_outcomes', 4);
    $this->assertDatabaseHas('import_outcomes', ['position' => 1, 'target_id' => $archive->id, 'reason' => null]);
    $this->assertDatabaseHas('import_outcomes', ['position' => 2, 'target_id' => null, 'reason' => 'unknown_shape']);
    expect(DB::table('import_outcomes')->whereNotNull('replayed_key_hash')->count())->toBe(2);

    $progress = monitoringProgress($tenant, 'initial', $table);
    expect($progress['position'])->toBe(3)
        ->and(array_sum(array_column($progress['outcomes'], 'count')))->toBe(3);
    expect(monitoringProgress($tenant, 'later', $table)['outcomes'])->toBe([['reason' => null, 'count' => 1]]);
    $this->assertDatabaseCount('exchange_definitions', 0);
    $this->assertDatabaseCount('channel_origins', 0);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
})->with([
    'catalog execution history' => ['plenty_catalog_statuses', 17],
    'catalog status logging' => ['plenty_catalog_status_logging', 10],
    'channel monitoring history' => ['plenty_channel_activity_monitor', 11],
    'API log history' => ['plenty_api_log', 9],
]);

it('archives matched and unmatched UUID-like positions without parent links', function (): void {
    $tenant = Tenant::factory()->create()->id;
    $overlap = '11111111-2222-4333-8444-555555555555';
    $unmatched = '66666666-7777-4888-8999-000000000000';
    $input = [
        'plenty_catalog_status_logging' => [array_pad([1, $overlap], 10, null), array_pad([2, $unmatched], 10, null)],
        'plenty_channel_activity_monitor' => [array_pad([1, $overlap], 11, null)],
        'plenty_catalog_statuses' => [array_pad([1, $overlap], 17, null)],
        'plenty_api_log' => [array_pad([1, $overlap], 9, null)],
    ];

    expect(archiveMonitoring($tenant, 'overlap', $input))->toBe(array_map('count', $input));
    $this->assertDatabaseCount('archived_monitoring_rows', 5);
    $this->assertDatabaseCount('import_outcomes', 5);
    foreach ($input as $table => $rows) {
        expect(monitoringProgress($tenant, 'overlap', $table)['outcomes'])->toBe([['reason' => null, 'count' => count($rows)]]);
    }
    $this->assertDatabaseCount('channel_origins', 0);
    $this->assertDatabaseCount('exchange_definitions', 0);
});

it('quarantines missing ambiguous and foreign assignments and prevents snapshot rebinding', function (): void {
    $tenant = Tenant::factory()->create()->id;
    $other = Tenant::factory()->create()->id;
    $table = 'plenty_catalog_statuses';
    $input = [$table => [array_pad([1, 'fixture-shop', 'fixture-warehouse', 'fixture-accounting-location'], 17, null)]];

    foreach ([
        'missing_assignment' => [],
        'ambiguous_assignment' => [$tenant, $other],
        'tenant_mismatch' => [$other],
    ] as $reason => $assignment) {
        expect(archiveMonitoring($tenant, $reason, $input, $assignment))->toBe([$table => 1]);
        expect(monitoringProgress($tenant, $reason, $table)['outcomes'])->toBe([['reason' => $reason, 'count' => 1]]);
    }

    expect(fn () => app(TenantContext::class)->run(
        $tenant,
        fn () => app(ArchiveExchangeMonitoring::class)->execute(
            'monitoring-fixture',
            'missing_assignment',
            ['monitoring-fixture' => [$tenant]],
            [$table => fn (): never => throw new RuntimeException('An invalid retry opened a reader.')],
        ),
    ))->toThrow(InvalidArgumentException::class, 'The exchange monitoring snapshot assignment changed.');

    $this->assertDatabaseCount('archived_monitoring_rows', 0);
    $this->assertDatabaseCount('import_outcomes', 3);
    expect(archiveMonitoring($tenant, 'corrected-assignment', $input))->toBe([$table => 1]);
    $this->assertDatabaseCount('archived_monitoring_rows', 1);
    $this->assertDatabaseCount('stores', 0);
    $this->assertDatabaseCount('warehouses', 0);
    $this->assertDatabaseCount('accounting_locations', 0);
});

it('isolates archive identities and access for two assigned tenants', function (): void {
    $first = Tenant::factory()->create()->id;
    $second = Tenant::factory()->create()->id;
    $table = 'plenty_api_log';
    $input = [$table => [array_pad([1, 'synthetic API log'], 9, null)]];

    expect(archiveMonitoring($first, 'isolated', $input))->toBe([$table => 1]);
    expect(archiveMonitoring($second, 'isolated', $input))->toBe([$table => 1]);
    $firstId = DB::table('archived_monitoring_rows')->where('tenant_id', $first)->sole()->id;
    app(TenantContext::class)->run($second, function () use ($firstId, $second): void {
        expect(ArchivedMonitoringRow::query()->find($firstId))->toBeNull()
            ->and(ArchivedMonitoringRow::query()->sole()->tenant_id)->toBe($second);
    });

    foreach ([$first, $second] as $tenant) {
        expect(monitoringProgress($tenant, 'isolated', $table)['position'])->toBe(1);
    }
    $this->assertDatabaseCount('import_outcomes', 2);
});

it('resumes at the first uncommitted occurrence after a checkpoint failure', function (): void {
    $tenant = Tenant::factory()->create()->id;
    $table = 'plenty_channel_activity_monitor';
    $input = [$table => [array_pad([1], 11, null), array_pad([2], 11, null)]];
    $armed = true;
    ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed): void {
        if ($armed && $checkpoint->position === 2) {
            $armed = false;
            throw new RuntimeException('Synthetic monitoring checkpoint interruption');
        }
    });

    expect(fn () => archiveMonitoring($tenant, 'interrupted', $input))
        ->toThrow(RuntimeException::class, 'Synthetic monitoring checkpoint interruption');
    $firstId = DB::table('archived_monitoring_rows')->sole()->id;
    $this->assertDatabaseCount('import_outcomes', 1);
    expect(monitoringProgress($tenant, 'interrupted', $table)['position'])->toBe(1);

    expect(archiveMonitoring($tenant, 'interrupted', $input))->toBe([$table => 2]);
    $this->assertDatabaseHas('archived_monitoring_rows', ['row_position' => 1, 'id' => $firstId]);
    $this->assertDatabaseHas('archived_monitoring_rows', ['row_position' => 2]);
    $this->assertDatabaseCount('archived_monitoring_rows', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
});
