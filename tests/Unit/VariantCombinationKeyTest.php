<?php

use App\Modules\PimAttributes\Domain\VariantCombinationKey;

it('builds the same combination key for a selection in either order', function (): void {
    $selection = [
        ['attribute_id' => 'color', 'value_id' => 'red'],
        ['attribute_id' => 'size', 'value_id' => 'large'],
    ];
    $key = VariantCombinationKey::fromSelection($selection);

    expect($key->valueIds)->toBe(['large', 'red'])
        ->and(VariantCombinationKey::fromSelection(array_reverse($selection))->fingerprint())->toBe($key->fingerprint());

    $selection[0]['value_id'] = 'green';
    expect(VariantCombinationKey::fromSelection($selection)->fingerprint())->not->toBe($key->fingerprint());
});

it('rejects empty selections and multiple values for an attribute', function (): void {
    expect(fn () => VariantCombinationKey::fromSelection([]))->toThrow(InvalidArgumentException::class, 'at least one');
    expect(fn () => VariantCombinationKey::fromSelection([
        ['attribute_id' => 'color', 'value_id' => 'green'],
        ['attribute_id' => 'color', 'value_id' => 'red'],
    ]))->toThrow(InvalidArgumentException::class, 'only one value per attribute');
});
