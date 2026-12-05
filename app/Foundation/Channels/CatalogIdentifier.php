<?php

namespace App\Foundation\Channels;

use InvalidArgumentException;

final class CatalogIdentifier
{
    public static function validate(string $identifier): void
    {
        if (strlen($identifier) > 255 || preg_match('/(*UCP)\S/u', $identifier) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $identifier) === 1) {
            throw new InvalidArgumentException('Catalog identifiers must be nonblank UTF-8 of up to 255 bytes without ASCII control characters.');
        }
    }
}
