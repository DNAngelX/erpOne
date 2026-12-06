<?php

namespace App\Modules\AnalyticsSettings\Domain;

final class StatisticConfigLayout
{
    public const WIDTH = 4;

    public static function recognizes(mixed $row): bool
    {
        return is_array($row)
            && array_is_list($row)
            && count($row) === self::WIDTH
            && is_int($row[0])
            && is_string($row[1])
            && is_string($row[2])
            && is_int($row[3]);
    }
}
