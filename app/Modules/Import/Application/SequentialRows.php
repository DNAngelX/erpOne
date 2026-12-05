<?php

namespace App\Modules\Import\Application;

use Generator;
use UnexpectedValueException;

/** Adapt a forward-only positional input opened at the start of its immutable snapshot. */
final readonly class SequentialRows
{
    /** @param iterable<mixed> $rows */
    public function __construct(private iterable $rows) {}

    public function __invoke(int $committed): Generator
    {
        $position = 0;
        foreach ($this->rows as $row) {
            $position++;
            if ($position > $committed) {
                yield $row;
            }
        }

        if ($position < $committed) {
            throw new UnexpectedValueException('The input ended before its saved checkpoint.');
        }
    }
}
