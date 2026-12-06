<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsSettings\Application\ImportChannelSettings;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

function channelSettingsFixtureDispositions(): array
{
    return [
        'plenty_channel_statuses' => [10, 'archive_runtime_status'],
        'plenty_channel_process_statuses' => [22, 'regenerate_runtime_status'],
        'plenty_item_listing_market_ebay_seller_profile' => [6, 'archive_provider_profile'],
        'plenty_market_inactive_sku' => [15, 'archive_only'],
        'plenty_market_inactive_sku_tmp' => [15, 'archive_only'],
        'plenty_market_credentials' => [8, 'configure_target_credentials'],
        'plenty_amazon_settings' => [7, 'configure_in_channel_adapter'],
        'kaufland_settings' => [2, 'configure_in_channel_adapter'],
        'plenty_market_component' => [4, 'defer_generic_channel_mapping'],
        'plenty_amazon_account_channels' => [5, 'defer_to_channel_adapter'],
        'plenty_item_listing_market_account' => [9, 'defer_to_channel_adapter'],
        'plenty_market_storno' => [4, 'adapter_only'],
    ];
}

function importChannelSettings(IdentityFixture $identity, array $readers, string $snapshot = 'channel-settings-fixture'): array
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(ImportChannelSettings::class)->execute('fixture-installation-a', $snapshot, $readers),
    );
}

function channelSettingsCheckpoint(IdentityFixture $identity, string $table, string $snapshot = 'channel-settings-fixture'): object
{
    return DB::table('import_checkpoints')->where([
        'tenant_id' => $identity->tenant->id,
        'source_hash' => hash('sha256', serialize(['fixture-installation-a', $table])),
        'source_table_hash' => hash('sha256', $table),
        'snapshot_hash' => hash('sha256', $snapshot),
    ])->sole();
}

it('reconciles all twelve table dispositions with stable row provenance on replay', function (): void {
    $tenant = IdentityFixture::create();
    Queue::fake();
    $dispositions = channelSettingsFixtureDispositions();
    $readers = [];
    $offsets = [];
    foreach ($dispositions as $table => [$width]) {
        $row = array_pad([71, 'synthetic retained value'], $width, null);
        $readers[$table] = function (int $offset) use ($table, $row, &$offsets): array {
            $offsets[$table][] = $offset;

            return array_slice([$row, [$row[0]], $row], $offset);
        };
    }

    $counts = array_fill_keys(array_keys($dispositions), 3);
    expect(importChannelSettings($tenant, $readers))->toBe($counts);
    $first = DB::table('import_outcomes')->orderBy('id')->get()->all();

    expect(importChannelSettings($tenant, $readers))->toBe($counts)
        ->and(DB::table('import_outcomes')->orderBy('id')->get()->all())->toEqual($first)
        ->and($offsets)->toBe(array_fill_keys(array_keys($dispositions), [0, 3]));

    foreach ($dispositions as $table => [, $reason]) {
        $checkpoint = channelSettingsCheckpoint($tenant, $table);
        $outcomes = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();
        expect((int) $checkpoint->position)->toBe(3)
            ->and($outcomes->pluck('reason')->all())->toBe([$reason, 'unknown_shape', $reason])
            ->and($outcomes->pluck('position')->map(fn ($position): int => (int) $position)->all())->toBe([1, 2, 3]);
        foreach ($outcomes as $outcome) {
            expect($outcome->tenant_id)->toBe($tenant->tenant->id)
                ->and($outcome->source_hash)->toBe($checkpoint->source_hash)
                ->and($outcome->key_hash)->toBeNull()
                ->and($outcome->rejected_key_hash)->toBeNull()
                ->and($outcome->target_id)->toBeNull()
                ->and($outcome->fingerprint)->toBeNull();
        }
    }

    $this->assertDatabaseCount('import_checkpoints', 12);
    $this->assertDatabaseCount('import_outcomes', 36);
    $this->assertDatabaseCount('channel_settings', 0);
    $this->assertDatabaseCount('channel_adapter_references', 0);
    $this->assertDatabaseCount('provider_event_receipts', 0);
    $this->assertDatabaseCount('channel_origins', 0);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
});

it('rolls back an interrupted outcome and retries from the last committed tenant offset', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $readers = array_fill_keys(array_keys(channelSettingsFixtureDispositions()), fn (): array => []);
    $table = 'plenty_channel_statuses';
    $offsets = [];
    $readers[$table] = function (int $offset) use (&$offsets): array {
        $offsets[] = $offset;

        return array_slice([array_fill(0, 10, null), 'malformed row'], $offset);
    };

    $interrupt = true;
    Event::listen('eloquent.updated: '.ImportCheckpoint::class, function (ImportCheckpoint $checkpoint) use (&$interrupt): void {
        if ($interrupt && $checkpoint->wasChanged('position') && (int) $checkpoint->position === 2) {
            throw new RuntimeException('Synthetic channel settings interruption.');
        }
    });

    expect(fn () => importChannelSettings($tenant, $readers))->toThrow(RuntimeException::class, 'Synthetic channel settings interruption.')
        ->and((int) channelSettingsCheckpoint($tenant, $table)->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);

    $interrupt = false;
    expect(importChannelSettings($other, $readers)[$table])->toBe(2)
        ->and(importChannelSettings($tenant, $readers)[$table])->toBe(2)
        ->and($offsets)->toBe([0, 0, 1])
        ->and(channelSettingsCheckpoint($other, $table)->id)->not->toBe(channelSettingsCheckpoint($tenant, $table)->id);
    foreach ([$tenant, $other] as $identity) {
        expect(DB::table('import_outcomes')->where('checkpoint_id', channelSettingsCheckpoint($identity, $table)->id)
            ->orderBy('position')->pluck('reason')->all())->toBe(['archive_runtime_status', 'unknown_shape']);
    }
    $this->assertDatabaseCount('import_outcomes', 4);
});

it('preserves Settings Tenant assignment quarantine for apparent channel references', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $readers = array_fill_keys(array_keys(channelSettingsFixtureDispositions()), fn (): array => []);
    $table = 'plenty_market_component';
    $readers[$table] = fn (int $offset): array => array_slice([[71, 72, 71, 'synthetic apparent reference']], $offset);

    foreach ([
        'missing_assignment' => [],
        'ambiguous_assignment' => ['fixture-installation-a' => [$tenant->tenant->id, $other->tenant->id]],
        'tenant_mismatch' => ['fixture-installation-a' => [$other->tenant->id]],
    ] as $reason => $assignments) {
        TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows(), $reason, assignments: $assignments);
        expect(importChannelSettings($tenant, $readers, $reason)[$table])->toBe(1);
        $outcome = DB::table('import_outcomes')->where('checkpoint_id', channelSettingsCheckpoint($tenant, $table, $reason)->id)->sole();
        expect($outcome->reason)->toBe('defer_generic_channel_mapping')
            ->and($outcome->target_id)->toBeNull()
            ->and(DB::table('import_outcomes')->where(['tenant_id' => $tenant->tenant->id, 'reason' => $reason])
                ->whereNull('target_id')->count())->toBe(5);
    }

    $this->assertDatabaseCount('stores', 0);
    $this->assertDatabaseCount('warehouses', 0);
    $this->assertDatabaseCount('accounting_locations', 0);
    $this->assertDatabaseCount('channel_settings', 0);
    $this->assertDatabaseCount('channel_origins', 0);
});

it('validates reader scope and tenant context before opening the private snapshot', function (): void {
    $tenant = IdentityFixture::create();
    $reader = fn () => throw new RuntimeException('The reader must stay closed.');
    $readers = array_fill_keys(array_keys(channelSettingsFixtureDispositions()), $reader);

    expect(fn () => app(ImportChannelSettings::class)->execute('fixture-installation-a', 'channel-settings-fixture', $readers))
        ->toThrow(LogicException::class, 'A tenant context is required.');

    unset($readers['plenty_market_storno']);
    $readers['unexpected_table'] = $reader;
    expect(fn () => importChannelSettings($tenant, $readers))
        ->toThrow(InvalidArgumentException::class, 'A reader is required for plenty_market_storno.');

    $this->assertDatabaseCount('import_checkpoints', 0);
});

it('registers no public channel settings operation', function (): void {
    foreach (Route::getRoutes() as $route) {
        expect($route->getActionName())->not->toContain('ChannelsSettings')
            ->and($route->uri())->not->toContain('channel-settings');
    }

    $contract = json_decode(file_get_contents(base_path('openapi/v1.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach (array_keys($contract['paths']) as $path) {
        expect($path)->not->toContain('channel-settings');
    }
});
