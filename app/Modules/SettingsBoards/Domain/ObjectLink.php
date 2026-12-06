<?php

namespace App\Modules\SettingsBoards\Domain;

use InvalidArgumentException;

final readonly class ObjectLink
{
    public const ACCOUNTING_LOCATION = 'accounting_location';

    public function __construct(public string $type, public string $id)
    {
        if ($type !== self::ACCOUNTING_LOCATION || ! preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/', $id)) {
            throw new InvalidArgumentException('A supported object type and canonical local ID are required.');
        }
    }
}
