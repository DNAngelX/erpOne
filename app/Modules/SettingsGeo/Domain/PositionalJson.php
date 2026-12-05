<?php

namespace App\Modules\SettingsGeo\Domain;

use RuntimeException;
use stdClass;

final class PositionalJson
{
    /** @param array<int, scalar|null>|stdClass $positions */
    public static function encode(array|stdClass $positions): string
    {
        // Use PHP's shortest round-tripping float format for staged keys and retained values.
        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false) {
            throw new RuntimeException('Geography import requires round-trip JSON precision.');
        }

        try {
            return json_encode($positions, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }
}
