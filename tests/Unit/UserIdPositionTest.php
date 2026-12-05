<?php

use App\Modules\Identity\Domain\UserIdPosition;

it('reads only the confirmed ID position and preserves large numeric keys without integer coercion', function (): void {
    $position = new UserIdPosition(80);
    $row = array_fill(0, 80, 19);
    $row[79] = '00018446744073709551616';
    expect($position->key($row))->toBe('18446744073709551616');

    foreach ([null, false, 1.5, -12, '+12', '1e2', 'text', '', str_repeat('9', 256)] as $unusable) {
        $row[79] = $unusable;
        expect($position->key($row))->toBeNull();
    }
});

it('rejects a confirmed position outside the historical user layout', function (int $position): void {
    expect(fn () => new UserIdPosition($position))->toThrow(InvalidArgumentException::class);
})->with([0, 81]);
