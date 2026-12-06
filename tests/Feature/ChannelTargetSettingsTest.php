<?php

use App\Foundation\Channels\ChannelAccessOwnership;
use App\Foundation\Channels\ChannelAdapterAccess;
use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Channels\ProvisionedChannelAccess;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsSettings\Application\ConfigureChannelSettings;
use App\Modules\ChannelsSettings\Application\ImportChannelSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IdentityFixture;

final class ChannelAccessOwnershipFixture implements ChannelAccessOwnership
{
    /** @var array<string, array<string, array<string, true>>> */
    public array $issued = [];

    public int $provisionCalls = 0;

    public function __construct(private readonly string $adapterId) {}

    public function adapterId(): string
    {
        return $this->adapterId;
    }

    public function provision(string $tenantId, string $accountId, ?string $referenceId = null): ProvisionedChannelAccess
    {
        $this->provisionCalls++;
        $referenceId ??= strtoupper((string) Str::ulid());
        $this->issued[$tenantId][$accountId][$referenceId] = true;

        return new ProvisionedChannelAccess($tenantId, $this->adapterId, $accountId, $referenceId);
    }

    public function owns(string $tenantId, string $accountId, string $referenceId): bool
    {
        return isset($this->issued[$tenantId][$accountId][$referenceId]);
    }
}

function registerChannelAccessOwnershipFixture(string $adapterId, string $registration = ''): ChannelAccessOwnershipFixture
{
    $verifier = new ChannelAccessOwnershipFixture($adapterId);
    $binding = ChannelAccessOwnershipFixture::class.':'.$adapterId.':'.$registration;
    app()->instance($binding, $verifier);
    app()->tag($binding, ChannelAccessOwnership::class);

    return $verifier;
}

it('records separately provisioned adapter access and rejects a stale rotation replay', function (): void {
    $tenant = IdentityFixture::create(['channels.settings.write']);
    $scope = app(TenantContext::class);
    $generic = app(ConfigureChannelSettings::class);
    $amazonAdapter = registerChannelAccessOwnershipFixture('amazon-fixture');
    $kauflandAdapter = registerChannelAccessOwnershipFixture('kaufland-fixture');
    $access = app(ChannelAdapterAccess::class);
    $account = strtoupper((string) Str::ulid());
    Queue::fake();

    $scope->run($tenant->tenant->id, function () use ($tenant, $generic, $access, $account, $amazonAdapter, $kauflandAdapter): void {
        $actor = (int) $tenant->user->id;
        app(OriginCatalog::class)->record('fixture-origin', 'fixture-channel');
        app(OriginCatalog::class)->record('fixture-second-origin', 'fixture-channel');
        expect($generic->enabled('fixture-origin'))->toBeNull();

        $generic->setEnabled($actor, 'fixture-origin', true);
        $generic->setEnabled($actor, 'fixture-second-origin', true);
        $amazon = $amazonAdapter->provision($tenant->tenant->id, $account);
        $kaufland = $kauflandAdapter->provision($tenant->tenant->id, $account);
        $access->record($actor, 'fixture-origin', $amazon);
        $access->record($actor, 'fixture-origin', $kaufland);
        $access->record($actor, 'fixture-second-origin', $amazon);

        $adapterRows = DB::table('channel_adapter_references')->orderBy('id')->get()->all();
        $settings = DB::table('channel_settings')->sole();
        $beforeImport = [$amazonAdapter->issued, $kauflandAdapter->issued];
        $readers = array_fill_keys(array_keys(ImportChannelSettings::TABLES), fn (): array => []);
        $legacy = array_pad(['synthetic historical access material'], 8, null);
        $readers['plenty_market_credentials'] = fn (int $offset): array => array_slice([$legacy], $offset);
        foreach (['plenty_amazon_settings' => 7, 'kaufland_settings' => 2] as $table => $width) {
            $row = array_fill(0, $width, 'synthetic historical adapter setting');
            $readers[$table] = fn (int $offset): array => array_slice([$row], $offset);
        }
        $import = app(ImportChannelSettings::class);
        $counts = $import->execute('fixture-installation-a', 'target-access-fixture', $readers);
        expect($counts['plenty_market_credentials'])->toBe(1)
            ->and($counts['plenty_amazon_settings'])->toBe(1)
            ->and($counts['kaufland_settings'])->toBe(1)
            ->and($import->execute('fixture-installation-a', 'target-access-fixture', $readers))->toBe($counts)
            ->and([$amazonAdapter->issued, $kauflandAdapter->issued])->toBe($beforeImport)
            ->and(DB::table('channel_adapter_references')->orderBy('id')->get()->all())->toEqual($adapterRows)
            ->and(DB::table('channel_settings')->sole())->toEqual($settings)
            ->and($generic->enabled('fixture-second-origin'))->toBeTrue()
            ->and($access->resolve('fixture-origin', 'amazon-fixture', $account))->toBe($amazon->referenceId);

        $rotated = $amazonAdapter->provision($tenant->tenant->id, $account);
        $access->record($actor, 'fixture-origin', $rotated, $amazon->referenceId);
        $access->record($actor, 'fixture-origin', $rotated, $amazon->referenceId);
        expect(fn () => $access->record($actor, 'fixture-origin', $amazon))->toThrow(DomainException::class)
            ->and($access->resolve('fixture-origin', 'amazon-fixture', $account))->toBe($rotated->referenceId)
            ->and($access->resolve('fixture-origin', 'kaufland-fixture', $account))->toBe($kaufland->referenceId)
            ->and($generic->enabled('fixture-origin'))->toBeTrue();
        expect(DB::table('channel_adapter_references')->orderBy('id')->pluck('id')->all())
            ->toBe(array_column($adapterRows, 'id'));
    });

    $this->assertDatabaseCount('channel_settings', 1);
    $this->assertDatabaseCount('channel_adapter_references', 2);
    $this->assertDatabaseCount('audit_log', 4);
    $this->assertDatabaseCount('provider_event_receipts', 0);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
});

it('accounts for a foreign historical credential without access until the active tenant receives a fresh reference', function (): void {
    $tenant = IdentityFixture::create(['channels.settings.write']);
    $other = IdentityFixture::create();
    $adapter = registerChannelAccessOwnershipFixture('fixture-adapter');
    $account = '01ARZ3NDEKTSV4RRFFQ69G5FA1';
    Queue::fake();

    app(TenantContext::class)->run($tenant->tenant->id, function () use ($tenant, $other, $adapter, $account): void {
        $actor = (int) $tenant->user->id;
        $origin = 'fixture-origin';
        $adapterId = $adapter->adapterId();
        $generic = app(ConfigureChannelSettings::class);
        $access = app(ChannelAdapterAccess::class);
        app(OriginCatalog::class)->record($origin, 'fixture-channel');
        $generic->setEnabled($actor, $origin, true);
        expect($generic->enabled($origin))->toBeTrue()
            ->and($access->resolve($origin, $adapterId, $account))->toBeNull();

        $foreign = $adapter->provision($other->tenant->id, $account, '01ARZ3NDEKTSV4RRFFQ69G5FB2');
        $table = 'plenty_market_credentials';
        $installation = 'fixture-installation-a';
        $snapshot = 'fresh-access-fixture';
        $row = [
            1,
            $foreign->referenceId,
            'fixture-text',
            'fixture-text',
            null,
            'fixture-text',
            '2020-01-01 00:00:00',
            '2020-01-01 00:00:00',
        ];
        $readers = array_fill_keys(array_keys(ImportChannelSettings::TABLES), fn (int $offset): array => []);
        $readers[$table] = fn (int $offset): array => array_slice([$row], $offset);
        $counts = array_fill_keys(array_keys($readers), 0);
        $counts[$table] = 1;
        $import = app(ImportChannelSettings::class);
        $outcomes = [];

        for ($run = 0; $run < 2; $run++) {
            expect($import->execute($installation, $snapshot, $readers))->toBe($counts);

            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $tenant->tenant->id,
                'source_hash' => hash('sha256', serialize([$installation, $table])),
                'source_table_hash' => hash('sha256', $table),
                'snapshot_hash' => hash('sha256', $snapshot),
            ])->sole();
            $outcome = DB::table('import_outcomes')->sole();
            $outcomes[] = $outcome;

            expect((int) $checkpoint->position)->toBe(1)
                ->and($outcome->checkpoint_id)->toBe($checkpoint->id)
                ->and($outcome->tenant_id)->toBe($tenant->tenant->id)
                ->and((int) $outcome->position)->toBe(1)
                ->and($outcome->reason)->toBe('configure_target_credentials')
                ->and($outcome->target_id)->toBeNull()
                ->and($adapter->provisionCalls)->toBe(1)
                ->and($generic->enabled($origin))->toBeTrue()
                ->and($access->resolve($origin, $adapterId, $account))->toBeNull();
            $this->assertDatabaseCount('channel_adapter_references', 0);
            $this->assertDatabaseCount('reference_outbox', 0);
            Queue::assertNothingPushed();
        }

        expect($outcomes[1])->toEqual($outcomes[0]);

        $fresh = $adapter->provision($tenant->tenant->id, $account, '01ARZ3NDEKTSV4RRFFQ69G5FB3');
        $access->record($actor, $origin, $fresh);

        $setting = DB::table('channel_settings')->where(['tenant_id' => $tenant->tenant->id, 'channel_id' => 'fixture-channel'])->sole();
        $reference = DB::table('channel_adapter_references')->sole();
        expect($access->resolve($origin, $adapterId, $account))->toBe($fresh->referenceId)
            ->and($reference->tenant_id)->toBe($tenant->tenant->id)
            ->and($reference->channel_setting_id)->toBe($setting->id)
            ->and($reference->adapter_id)->toBe($adapterId)
            ->and($reference->account_id)->toBe($account)
            ->and($reference->reference_id)->toBe($fresh->referenceId);
    });
});

it('isolates identical catalog and adapter keys and rolls back changes with their audit entries', function (): void {
    $first = IdentityFixture::create(['channels.settings.write']);
    $second = IdentityFixture::create(['channels.settings.write']);
    $ungranted = IdentityFixture::create([], tenant: $second->tenant);
    $scope = app(TenantContext::class);
    $generic = app(ConfigureChannelSettings::class);
    $adapter = registerChannelAccessOwnershipFixture('fixture-adapter');
    $access = app(ChannelAdapterAccess::class);
    $account = strtoupper((string) Str::ulid());
    $firstAccess = $adapter->provision($first->tenant->id, $account);
    $secondAccess = $adapter->provision($second->tenant->id, $account);

    $scope->run($first->tenant->id, function () use ($first, $generic, $access, $firstAccess): void {
        $actor = (int) $first->user->id;
        app(OriginCatalog::class)->record('same-origin', 'same-channel');
        $generic->setEnabled($actor, 'same-origin', true);
        $access->record($actor, 'same-origin', $firstAccess);
    });

    $scope->run($second->tenant->id, function () use ($ungranted, $first, $second, $generic, $access, $account, $firstAccess, $secondAccess): void {
        $actor = (int) $second->user->id;
        app(OriginCatalog::class)->record('same-origin', 'same-channel');
        expect($generic->enabled('same-origin'))->toBeNull()
            ->and($access->resolve('same-origin', 'fixture-adapter', $account))->toBeNull()
            ->and(fn () => $generic->setEnabled((int) $first->user->id, 'same-origin', true))->toThrow(AuthorizationException::class)
            ->and(fn () => $generic->setEnabled((int) $ungranted->user->id, 'same-origin', true))->toThrow(AuthorizationException::class);

        $generic->setEnabled($actor, 'same-origin', false);
        expect(fn () => $access->record($actor, 'same-origin', $firstAccess))->toThrow(AuthorizationException::class)
            ->and(fn () => $access->record((int) $ungranted->user->id, 'same-origin', $secondAccess))->toThrow(AuthorizationException::class);

        $legacy = new ProvisionedChannelAccess($second->tenant->id, 'fixture-adapter', $account, 'synthetic legacy access value');
        expect(fn () => $access->record($actor, 'same-origin', $legacy))->toThrow(InvalidArgumentException::class);

        expect(fn () => DB::transaction(function () use ($actor, $generic, $access, $secondAccess): void {
            $generic->setEnabled($actor, 'same-origin', true);
            $access->record($actor, 'same-origin', $secondAccess);
            throw new RuntimeException('Synthetic target configuration failure.');
        }))->toThrow(RuntimeException::class, 'Synthetic target configuration failure.')
            ->and($generic->enabled('same-origin'))->toBeFalse()
            ->and($access->resolve('same-origin', 'fixture-adapter', $account))->toBeNull();

        $access->record($actor, 'same-origin', $secondAccess);
        expect($access->resolve('same-origin', 'fixture-adapter', $account))->toBe($secondAccess->referenceId);
    });

    $scope->run($first->tenant->id, function () use ($generic, $access, $account, $firstAccess): void {
        expect($generic->enabled('same-origin'))->toBeTrue()
            ->and($access->resolve('same-origin', 'fixture-adapter', $account))->toBe($firstAccess->referenceId);
    });

    $this->assertDatabaseCount('channel_settings', 2);
    $this->assertDatabaseCount('channel_adapter_references', 2);
    $this->assertDatabaseCount('audit_log', 4);
});

it('rejects handoffs without verified adapter ownership before writing references or audit entries', function (): void {
    $first = IdentityFixture::create(['channels.settings.write']);
    $second = IdentityFixture::create(['channels.settings.write']);
    $adapter = registerChannelAccessOwnershipFixture('fixture-adapter');
    $ambiguousAdapter = registerChannelAccessOwnershipFixture('ambiguous-fixture', 'first');
    registerChannelAccessOwnershipFixture('ambiguous-fixture', 'second');
    $scope = app(TenantContext::class);
    $access = app(ChannelAdapterAccess::class);
    $account = '01ARZ3NDEKTSV4RRFFQ69G5FA1';
    $foreign = $adapter->provision($first->tenant->id, $account, '01ARZ3NDEKTSV4RRFFQ69G5FB2');

    foreach ([$first, $second] as $identity) {
        $scope->run($identity->tenant->id, function () use ($identity, $first, $access, $foreign): void {
            $actor = (int) $identity->user->id;
            app(OriginCatalog::class)->record('fixture-origin', 'fixture-channel');
            app(ConfigureChannelSettings::class)->setEnabled($actor, 'fixture-origin', true);
            if ($identity === $first) {
                $access->record($actor, 'fixture-origin', $foreign);
            }
        });
    }

    $scope->run($second->tenant->id, function () use ($second, $adapter, $ambiguousAdapter, $access, $account, $foreign): void {
        $tenantId = $second->tenant->id;
        $actor = (int) $second->user->id;
        $references = DB::table('channel_adapter_references')->get()->all();
        $audit = DB::table('audit_log')->orderBy('id')->get()->all();
        $otherAccount = $adapter->provision($tenantId, '01ARZ3NDEKTSV4RRFFQ69G5FA2');
        $ambiguous = $ambiguousAdapter->provision($tenantId, $account);
        $unknownReference = '01ARZ3NDEKTSV4RRFFQ69G5FB3';

        foreach ([
            new ProvisionedChannelAccess($tenantId, $foreign->adapterId, $account, $foreign->referenceId),
            new ProvisionedChannelAccess($tenantId, $foreign->adapterId, $account, $unknownReference),
            new ProvisionedChannelAccess($tenantId, $foreign->adapterId, $account, $otherAccount->referenceId),
            new ProvisionedChannelAccess($tenantId, 'unregistered-fixture', $account, $unknownReference),
            $ambiguous,
        ] as $unverified) {
            expect(fn () => $access->record($actor, 'fixture-origin', $unverified))->toThrow(AuthorizationException::class)
                ->and($access->resolve('fixture-origin', $unverified->adapterId, $account))->toBeNull()
                ->and(DB::table('channel_adapter_references')->get()->all())->toEqual($references)
                ->and(DB::table('audit_log')->orderBy('id')->get()->all())->toEqual($audit);
        }

        $valid = $adapter->provision($tenantId, $account);
        $access->record($actor, 'fixture-origin', $valid);
        expect($access->resolve('fixture-origin', $valid->adapterId, $account))->toBe($valid->referenceId);
    });

    $this->assertDatabaseCount('channel_adapter_references', 2);
    $this->assertDatabaseCount('audit_log', 4);
});
