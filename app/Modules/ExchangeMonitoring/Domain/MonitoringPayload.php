<?php

namespace App\Modules\ExchangeMonitoring\Domain;

final class MonitoringPayload
{
    /** @param list<scalar|null> $row */
    public static function encode(array $row): string
    {
        // Source cells are scalar or null. An array marks a binary double.
        return serialize(array_map(static fn (string|int|float|bool|null $value): mixed => is_float($value)
            ? [pack('E', $value)]
            : $value, $row));
    }
}
