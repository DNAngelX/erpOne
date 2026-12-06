<?php

use App\Modules\SettingsBoards\Domain\ObjectLink;

it('accepts a supported object type and a canonical local ID', function (): void {
    $id = '01j00000000000000000000001';
    $link = new ObjectLink('accounting_location', $id);

    expect($link->type)->toBe('accounting_location')
        ->and($link->id)->toBe($id);
});

it('rejects unsupported types and invalid local IDs', function (string $type, string $id): void {
    expect(fn () => new ObjectLink($type, $id))->toThrow(InvalidArgumentException::class);
})->with([
    ['warehouse', '01j00000000000000000000001'],
    ['accounting_location', '71'],
    ['accounting_location', '01J00000000000000000000001'],
    ['accounting_location', '81j00000000000000000000001'],
]);
