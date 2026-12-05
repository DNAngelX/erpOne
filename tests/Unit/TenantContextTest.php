<?php

use App\Foundation\Tenancy\TenantContext;

it('fails closed outside a tenant context', function (): void {
    expect(fn () => (new TenantContext)->id())->toThrow(LogicException::class);
});

it('restores tenant context after an exception and rejects tenant switching', function (): void {
    $context = new TenantContext;
    expect(fn () => $context->run('first', fn () => $context->run('second', fn () => $context->id())))
        ->toThrow(LogicException::class, 'The active tenant cannot be changed');
    expect(fn () => $context->id())->toThrow(LogicException::class);
    expect($context->run('third', fn () => $context->id()))->toBe('third');
});
