<?php

namespace App\Modules\Identity\Domain;

use InvalidArgumentException;

/** Confirmed one-based position in this source's plenty_user layout. */
final readonly class UserIdPosition
{
    public function __construct(private int $position)
    {
        if ($position < 1 || $position > 80) {
            throw new InvalidArgumentException('A user ID position must be within the 80-column layout.');
        }
    }

    /** @param list<scalar|null> $row */
    public function key(array $row): ?string
    {
        $value = $row[$this->position - 1];
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $digits = (string) $value;
        if ($digits === '' || ! ctype_digit($digits)) {
            return null;
        }

        $key = ltrim($digits, '0');

        if (strlen($key) > 255) {
            return null;
        }

        return $key === '' ? '0' : $key;
    }
}
