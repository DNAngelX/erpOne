<?php

use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Channels\ProviderEvent;
use App\Foundation\Channels\ProviderEventAdapter;
use App\Foundation\Channels\ProviderEventIngestor;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Models\Tenant;
use Illuminate\Support\Facades\DB;

function flatFixtureProviderAdapter(): ProviderEventAdapter
{
    return new class implements ProviderEventAdapter
    {
        public function normalize(array $delivery): ProviderEvent
        {
            return new ProviderEvent($delivery['id'], $delivery['origin'], $delivery['channel']);
        }
    };
}

it('deduplicates both adapter formats and retains the tenant and catalog association during reassignment', function (): void {
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $context = app(TenantContext::class);
    $ingestor = app(ProviderEventIngestor::class);
    $catalog = app(OriginCatalog::class);
    $flatAdapter = flatFixtureProviderAdapter();
    $nestedAdapter = new class implements ProviderEventAdapter
    {
        public function normalize(array $delivery): ProviderEvent
        {
            return new ProviderEvent($delivery['delivery'], $delivery['sale']['origin'], $delivery['sale']['channel']);
        }
    };

    $fixture = ['id' => 'event-1', 'origin' => 'shop-origin', 'channel' => 'shop-channel'];
    $context->run($tenant->id, function () use ($tenant, $otherTenant, $context, $ingestor, $catalog, $flatAdapter, $nestedAdapter, $fixture): void {
        $otherDelivery = ['delivery' => 'event-1', 'sale' => ['origin' => 'market-origin', 'channel' => 'market-channel']];
        for ($delivery = 0; $delivery < 2; $delivery++) {
            $ingestor->ingest('shop-source', $flatAdapter, $fixture);
            $ingestor->ingest('market-source', $nestedAdapter, $otherDelivery);
        }

        $association = ['origin_id' => 'shop-origin', 'channel_id' => 'shop-channel'];
        expect($catalog->resolve('shop-origin'))->toBe($association)
            ->and($catalog->resolve('market-origin'))->toBe(['origin_id' => 'market-origin', 'channel_id' => 'market-channel']);
        $this->assertDatabaseCount('provider_event_receipts', 2);
        $this->assertDatabaseCount('channel_origins', 2);
        $receiptId = DB::table('provider_event_receipts')
            ->where('tenant_id', $tenant->id)->where('source_id', 'shop-source')->where('event_id', 'event-1')->value('id');
        expect($receiptId)->not->toBeNull();

        $ingestor->ingest('shop-source', $nestedAdapter, [
            'delivery' => 'event-1',
            'sale' => ['origin' => 'shop-origin', 'channel' => 'shop-channel'],
            'tenant_id' => $otherTenant->id,
        ]);
        $ingestor->ingest('shop-source', $nestedAdapter, [
            'delivery' => 'event-2',
            'sale' => ['origin' => 'new-origin', 'channel' => 'shop-channel'],
            'tenant_id' => $otherTenant->id,
        ]);

        expect($context->id())->toBe($tenant->id)
            ->and($catalog->resolve('shop-origin'))->toBe($association)
            ->and($catalog->resolve('new-origin'))->toBe(['origin_id' => 'new-origin', 'channel_id' => 'shop-channel']);
        $this->assertDatabaseHas('provider_event_receipts', [
            'id' => $receiptId, 'tenant_id' => $tenant->id, 'source_id' => 'shop-source', 'event_id' => 'event-1',
        ]);
        $this->assertDatabaseHas('provider_event_receipts', [
            'tenant_id' => $tenant->id, 'source_id' => 'shop-source', 'event_id' => 'event-2',
        ]);
        $this->assertDatabaseMissing('provider_event_receipts', ['tenant_id' => $otherTenant->id]);
        $this->assertDatabaseCount('provider_event_receipts', 3);
        $this->assertDatabaseCount('channel_origins', 3);
    });

    $context->run($otherTenant->id, function () use ($ingestor, $catalog, $flatAdapter, $fixture): void {
        expect($catalog->resolve('shop-origin'))->toBeNull()
            ->and($catalog->resolve('new-origin'))->toBeNull();

        $ingestor->ingest('shop-source', $flatAdapter, array_replace($fixture, ['channel' => 'other-tenant-channel']));
        expect($catalog->resolve('shop-origin'))->toBe(['origin_id' => 'shop-origin', 'channel_id' => 'other-tenant-channel']);
    });

    expect($context->run($tenant->id, fn () => $catalog->resolve('shop-origin')))
        ->toBe(['origin_id' => 'shop-origin', 'channel_id' => 'shop-channel']);
    $this->assertDatabaseCount('provider_event_receipts', 4);
});

it('rejects event key reuse and rolls back a receipt when the catalog rejects its association', function (): void {
    $tenant = Tenant::factory()->create();
    $ingestor = app(ProviderEventIngestor::class);
    $catalog = app(OriginCatalog::class);
    $adapter = flatFixtureProviderAdapter();
    $fixture = ['id' => 'event-1', 'origin' => 'shop-origin', 'channel' => 'shop-channel'];

    app(TenantContext::class)->run($tenant->id, function () use ($adapter, $ingestor, $catalog, $fixture): void {
        $ingestor->ingest('shop-source', $adapter, $fixture);

        expect(fn () => $ingestor->ingest('shop-source', $adapter, array_replace($fixture, ['origin' => 'changed-origin'])))
            ->toThrow(DomainException::class, 'The event identifier already has a different association.');

        $next = array_replace($fixture, ['id' => 'event-2', 'channel' => 'conflicting-channel']);
        expect(fn () => $ingestor->ingest('shop-source', $adapter, $next))
            ->toThrow(DomainException::class, 'The origin already has a different association.');

        $this->assertDatabaseCount('provider_event_receipts', 1);
        expect($catalog->resolve('changed-origin'))->toBeNull()
            ->and($catalog->resolve('shop-origin'))->toBe(['origin_id' => 'shop-origin', 'channel_id' => 'shop-channel']);

        $ingestor->ingest('shop-source', $adapter, array_replace($next, ['channel' => 'shop-channel']));
        $this->assertDatabaseHas('provider_event_receipts', ['source_id' => 'shop-source', 'event_id' => 'event-2']);
        $this->assertDatabaseCount('provider_event_receipts', 2);
        $this->assertDatabaseCount('channel_origins', 1);
    });
});

it('rejects invalid normalized catalog identifiers and permits a corrected retry', function (string $field, string $identifier): void {
    $tenant = Tenant::factory()->create();
    $ingestor = app(ProviderEventIngestor::class);
    $catalog = app(OriginCatalog::class);
    $adapter = flatFixtureProviderAdapter();
    $fixture = ['id' => 'event-oversized', 'origin' => 'shop-origin', 'channel' => 'shop-channel'];

    app(TenantContext::class)->run($tenant->id, function () use ($tenant, $ingestor, $catalog, $adapter, $fixture, $field, $identifier): void {
        $invalid = array_replace($fixture, [$field => $identifier]);
        expect(fn () => $ingestor->ingest('shop-source', $adapter, $invalid))
            ->toThrow(InvalidArgumentException::class, 'Catalog identifiers must be nonblank UTF-8 of up to 255 bytes without ASCII control characters.');
        $this->assertDatabaseCount('provider_event_receipts', 0);
        $this->assertDatabaseCount('channel_origins', 0);

        $ingestor->ingest('shop-source', $adapter, $fixture);

        $this->assertDatabaseCount('provider_event_receipts', 1);
        $this->assertDatabaseHas('provider_event_receipts', [
            'tenant_id' => $tenant->id, 'source_id' => 'shop-source', 'event_id' => $fixture['id'],
        ]);
        $this->assertDatabaseCount('channel_origins', 1);
        expect($catalog->resolve('shop-origin'))->toBe(['origin_id' => 'shop-origin', 'channel_id' => 'shop-channel']);
    });
})->with([
    'oversized origin' => ['origin', str_repeat('o', 256)],
    'oversized channel' => ['channel', str_repeat('é', 128)],
    'blank origin' => ['origin', "\u{00a0}"],
    'control character in channel' => ['channel', "shop\x7fchannel"],
    'invalid UTF-8 in channel' => ['channel', "\xff"],
]);

it('requires a tenant context before invoking the adapter', function (): void {
    $adapter = new class implements ProviderEventAdapter
    {
        public function normalize(array $delivery): ProviderEvent
        {
            throw new RuntimeException('The adapter must not be invoked.');
        }
    };

    expect(fn () => app(ProviderEventIngestor::class)->ingest('shop-source', $adapter, []))
        ->toThrow(LogicException::class, 'A tenant context is required.');
    $this->assertDatabaseCount('provider_event_receipts', 0);
});
