<?php

namespace App\Modules\Import\Domain;

use Closure;
use InvalidArgumentException;

final readonly class RowLayout
{
    /** @param (Closure(list<mixed>): ?string)|null $sourceKey */
    public function __construct(private int $width, private ?Closure $sourceKey)
    {
        if ($width < 1) {
            throw new InvalidArgumentException('Row width must be positive.');
        }
    }

    public function identify(mixed $row): string|QuarantineReason
    {
        if (! is_array($row) || ! array_is_list($row) || count($row) !== $this->width) {
            return QuarantineReason::UnknownShape;
        }

        foreach ($row as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return QuarantineReason::UnknownShape;
            }
        }

        $key = $this->sourceKey?->__invoke($row);

        return is_string($key) && $key !== '' ? $key : QuarantineReason::MissingKey;
    }
}
