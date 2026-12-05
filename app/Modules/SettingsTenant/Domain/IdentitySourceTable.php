<?php

namespace App\Modules\SettingsTenant\Domain;

use RuntimeException;

enum IdentitySourceTable: string
{
    case Store = 'plenty_webstore';
    case Warehouse = 'plenty_storehouse';
    case AccountingLocation = 'plenty_accounting_location';

    public function width(): int
    {
        return match ($this) {
            self::Store => 6,
            self::Warehouse => 27,
            self::AccountingLocation => 4,
        };
    }

    /** @param list<scalar|null> $row */
    public function sourceKey(array $row): ?string
    {
        $id = self::integer($row[0]);

        if ($id === null || ($id === 0 && $this !== self::Store)) {
            return null;
        }

        return (string) $id;
    }

    public function keyFromPartialRow(mixed $row): ?string
    {
        return is_array($row) && array_key_exists(0, $row) ? $this->sourceKey($row) : null;
    }

    /** @param list<scalar|null> $row */
    public function shopSourceId(array $row): ?int
    {
        return self::integer($row[3]);
    }

    /**
     * @param  list<scalar|null>  $row
     * @return array<string, int|string|null>
     */
    public function fields(array $row): array
    {
        return match ($this) {
            self::Store => [
                'type' => self::text($row[1]),
                'store_identifier' => self::integer($row[2]),
                'name' => self::text($row[3]),
            ],
            self::Warehouse => [
                'name' => self::text($row[1]),
                'type_id' => self::integer($row[6]),
                'storage_location_type' => self::integer($row[12]),
                'storage_location_zone' => self::integer($row[13]),
                'logistics_type' => self::integer($row[20]),
            ],
            self::AccountingLocation => [
                'country_source_id' => self::integer($row[1]),
                'name' => self::text($row[2]),
            ],
        };
    }

    /** @param list<scalar|null> $row */
    public function retainedPositions(array $row): string
    {
        $mapped = match ($this) {
            self::Store => [1, 2, 3, 4],
            self::Warehouse => [1, 2, 7, 13, 14, 21],
            self::AccountingLocation => [1, 2, 3, 4],
        };
        $retained = [];
        foreach ($row as $index => $value) {
            $position = $index + 1;
            if (! in_array($position, $mapped, true)) {
                $retained[$position] = $value;
            }
        }

        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false) {
            throw new RuntimeException('Identity import requires round-trip JSON precision.');
        }

        try {
            return json_encode((object) $retained, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (! is_string($value) || ! ctype_digit($value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        $number = (int) $digits;

        return (string) $number === ($digits === '' ? '0' : $digits) ? $number : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && mb_strlen($value, 'UTF-8') <= 255 ? $value : null;
    }
}
