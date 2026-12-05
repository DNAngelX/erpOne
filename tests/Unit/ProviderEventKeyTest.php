<?php

use App\Modules\ChannelsAdapters\Domain\ProviderEventKey;

it('preserves exact source and event identifiers in separate key components', function (): void {
    $key = new ProviderEventKey('shop', 'Order-7');

    expect($key->hash())->toBe((new ProviderEventKey('shop', 'Order-7'))->hash())
        ->not->toBe((new ProviderEventKey('shop', 'order-7'))->hash())
        ->not->toBe((new ProviderEventKey('Shop', 'Order-7'))->hash())
        ->not->toBe((new ProviderEventKey('shopO', 'rder-7'))->hash());
});

it('rejects invalid source and event identifiers', function (string $identifier): void {
    expect(fn () => new ProviderEventKey($identifier, 'event'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ProviderEventKey('source', $identifier))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'unicode whitespace' => ["\u{00a0}"],
    'more than 255 bytes' => [str_repeat('é', 128)],
    'invalid UTF-8' => ["event\xff"],
    'ASCII control' => ["event\x00"],
]);
