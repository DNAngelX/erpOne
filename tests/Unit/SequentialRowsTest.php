<?php

use App\Modules\Import\Application\SequentialRows;

it('resumes a forward-only input by ordinal and reads subsequent rows on demand', function (): void {
    $reads = 0;
    $input = function () use (&$reads): Generator {
        foreach (['already committed', 'next', 'last'] as $value) {
            $reads++;
            yield 42 => [$value];
        }
    };
    $remaining = (new SequentialRows($input()))(1);

    expect($reads)->toBe(0)
        ->and($remaining->current())->toBe(['next'])
        ->and($reads)->toBe(2);
    $remaining->next();
    expect($remaining->current())->toBe(['last'])
        ->and($reads)->toBe(3);
});

it('rejects a truncated snapshot and accepts an exact end-of-stream checkpoint', function (): void {
    $input = new SequentialRows([['first']]);

    expect(iterator_to_array($input(1)))->toBe([])
        ->and(fn () => iterator_to_array($input(2)))->toThrow(UnexpectedValueException::class);
});
