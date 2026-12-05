<?php

namespace App\Modules\Import\Domain;

final class RowFingerprint
{
    /** @param list<scalar|null> $row */
    public static function of(array $row): string
    {
        $digest = hash_init('sha256');
        foreach ($row as $cell) {
            // Encode floats directly so PHP's output precision cannot change a stored identity check.
            hash_update($digest, is_float($cell) ? 'd'.pack('E', $cell) : serialize($cell));
        }

        return hash_final($digest);
    }
}
