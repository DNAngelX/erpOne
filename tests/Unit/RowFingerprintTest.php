<?php

use App\Modules\Import\Domain\RowFingerprint;

it('distinguishes field types, boundaries and order while preserving equivalent positional values', function (): void {
    $rows = [[1], ['1'], [true], [1.0], [1.00000000000001], [null], [''], ['a', 'bc'], ['ab', 'c'], ['bc', 'a']];
    expect(array_unique(array_map(RowFingerprint::of(...), $rows)))->toHaveCount(count($rows));

    $cell = "\xff\x00";
    expect(RowFingerprint::of([&$cell, &$cell]))->toBe(RowFingerprint::of([$cell, $cell]));
});
