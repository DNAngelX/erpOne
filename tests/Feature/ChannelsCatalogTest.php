<?php

use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Models\Tenant;
use Illuminate\Support\Facades\DB;

it('resolves a recorded historical origin after its provider becomes inactive or is removed', function (): void {
    $tenant = Tenant::factory()->create();
    $scope = app(TenantContext::class);
    $association = ['origin_id' => 'fixture-origin', 'channel_id' => 'fixture-channel'];
    $providers = ['fixture-provider' => ['active' => true, 'association' => $association]];

    $register = function () use ($scope, $tenant, &$providers): void {
        $provider = $providers['fixture-provider'] ?? null;
        if ($provider !== null && $provider['active']) {
            $scope->run($tenant->id, fn () => app(OriginCatalog::class)->record(
                $provider['association']['origin_id'],
                $provider['association']['channel_id'],
            ));
        }
    };
    $resolve = fn (): ?array => $scope->run($tenant->id, fn () => app(OriginCatalog::class)->resolve($association['origin_id']));

    $register();
    expect($resolve())->toBe($association);

    $providers['fixture-provider']['active'] = false;
    expect($resolve())->toBe($association);

    unset($providers['fixture-provider']);
    expect($resolve())->toBe($association);
    $this->assertDatabaseCount('channel_origins', 1);
});

it('isolates identical origin identifiers and fails closed outside a tenant context', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $scope = app(TenantContext::class);
    $catalog = app(OriginCatalog::class);

    expect(fn () => $catalog->record('same-origin', 'first-channel'))->toThrow(LogicException::class, 'A tenant context is required.')
        ->and(fn () => $catalog->resolve('same-origin'))->toThrow(LogicException::class, 'A tenant context is required.');

    $scope->run($first->id, function () use ($catalog): void {
        $catalog->record('same-origin', 'first-channel');
        $catalog->record('first-only', 'first-channel');
    });

    $scope->run($second->id, function () use ($catalog): void {
        expect($catalog->resolve('same-origin'))->toBeNull();
        $catalog->record('same-origin', 'second-channel');
        expect($catalog->resolve('same-origin'))->toBe(['origin_id' => 'same-origin', 'channel_id' => 'second-channel'])
            ->and($catalog->resolve('first-only'))->toBeNull();
    });

    expect($scope->run($first->id, fn () => $catalog->resolve('same-origin')))
        ->toBe(['origin_id' => 'same-origin', 'channel_id' => 'first-channel']);
});

it('replays exact associations and rejects attempts to change the original channel', function (): void {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function (): void {
        $catalog = app(OriginCatalog::class);
        $catalog->record('Über', 'channel');
        $catalog->record('über', 'other-channel');
        $catalog->record('Über', 'channel');

        expect(fn () => $catalog->record('Über', 'other-channel'))->toThrow(DomainException::class)
            ->and($catalog->resolve('Über'))->toBe(['origin_id' => 'Über', 'channel_id' => 'channel'])
            ->and($catalog->resolve('über'))->toBe(['origin_id' => 'über', 'channel_id' => 'other-channel']);
    });

    $this->assertDatabaseCount('channel_origins', 2);
});

it('rejects invalid origin and channel identifiers', function (string $invalidId): void {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () use ($invalidId): void {
        $catalog = app(OriginCatalog::class);

        expect(fn () => $catalog->resolve($invalidId))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $catalog->record($invalidId, 'channel'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $catalog->record('origin', $invalidId))->toThrow(InvalidArgumentException::class);
    });

    $this->assertDatabaseCount('channel_origins', 0);
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'unicode whitespace' => ["\u{00a0}"],
    'more than 255 bytes' => [str_repeat('é', 128)],
    'invalid UTF-8' => ["origin\xff"],
    'ASCII control' => ["origin\x00"],
]);

it('rolls back a recording with its caller transaction and lets a retry record the same identifiers', function (): void {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function (): void {
        $catalog = app(OriginCatalog::class);

        expect(fn () => DB::transaction(function () use ($catalog): void {
            $catalog->record('fixture-origin', 'fixture-channel');
            throw new RuntimeException('Synthetic transaction failure.');
        }))->toThrow(RuntimeException::class, 'Synthetic transaction failure.')
            ->and($catalog->resolve('fixture-origin'))->toBeNull();

        $catalog->record('fixture-origin', 'fixture-channel');
        expect($catalog->resolve('fixture-origin'))->toBe(['origin_id' => 'fixture-origin', 'channel_id' => 'fixture-channel']);
    });
});
