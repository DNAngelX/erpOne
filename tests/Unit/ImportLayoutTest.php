<?php

use App\Modules\Import\Domain\QuarantineReason;
use App\Modules\Import\Domain\RowLayout;

it('rejects unrecognized positional shapes before extracting any key', function (mixed $row): void {
    $layout = new RowLayout(2, fn () => throw new LogicException('Unexpected key extraction.'));

    expect($layout->identify($row))->toBe(QuarantineReason::UnknownShape);
})->with([
    'scalar' => ['a'],
    'new column' => [['a', 'b', 'c']],
    'named columns' => [['key' => 'a', 'value' => 'b']],
    'short row' => [['a']],
    'nested field' => [['a', ['unexpected']]],
]);

it('requires a usable key and preserves the exact canonical identity', function (): void {
    $layout = new RowLayout(1, fn (array $row): ?string => $row[0]);

    expect($layout->identify([null]))->toBe(QuarantineReason::MissingKey)
        ->and($layout->identify(['']))->toBe(QuarantineReason::MissingKey)
        ->and($layout->identify(['0']))->toBe('0')
        ->and($layout->identify(['001']))->toBe('001')
        ->and(fn () => new RowLayout(0, fn () => 'x'))->toThrow(InvalidArgumentException::class);
});
