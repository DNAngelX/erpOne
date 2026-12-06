<?php

namespace App\Modules\PimProperties\Domain;

final class RetainedPropertyPayload
{
    /** @param list<scalar|null> $row */
    public static function encode(array $row): string
    {
        $cells = [];
        foreach ($row as $value) {
            // Source cells are scalars or null, so the array wrapper identifies a packed float.
            $cells[] = is_float($value) ? [pack('E', $value)] : $value;
        }

        return base64_encode(serialize($cells));
    }

    public static function field(string $payload, int $position): string|int|float|bool|null
    {
        $cell = unserialize(base64_decode($payload), ['allowed_classes' => false])[$position - 1];

        return is_array($cell) ? unpack('E', $cell[0])[1] : $cell;
    }
}
