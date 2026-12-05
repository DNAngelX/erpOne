<?php

namespace App\Modules\SettingsUnits\Domain;

use RuntimeException;

enum UnitSourceTable: string
{
    case Unit = 'plenty_unit';
    case Name = 'plenty_unit_lang';
    case Combination = 'plenty_unit_combination';

    public function width(): int
    {
        return $this === self::Unit ? 6 : 3;
    }

    public function sourceKey(mixed $row): ?string
    {
        $id = is_array($row) ? self::sourceId($row[0] ?? null) : null;
        if ($id === null || $this !== self::Name) {
            return $id;
        }

        $language = $row[1] ?? null;
        if (! self::isText($language) || $language === '') {
            return null;
        }

        return json_encode([$id, $language], JSON_THROW_ON_ERROR);
    }

    public static function sourceId(mixed $value): ?string
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[0-9]+\z/', (string) $value) !== 1) {
            return null;
        }

        $id = ltrim((string) $value, '0');

        return $id !== '' && strlen($id) <= 20 ? $id : null;
    }

    /** @param list<scalar|null> $row */
    public function hasValidFields(array $row): bool
    {
        return match ($this) {
            self::Unit => self::isText($row[2]) && json_encode($row) !== false,
            self::Name => self::isText($row[2]),
            self::Combination => self::sourceId($row[1]) !== null && self::isExactDecimal($row[2]),
        };
    }

    /** @param list<scalar|null> $row */
    public function retainedPositions(array $row): string
    {
        $positions = array_combine(range(1, $this->width()), $row);
        if ($this === self::Unit) {
            unset($positions[3]);
        }

        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false) {
            throw new RuntimeException('Unit import requires round-trip JSON precision.');
        }

        try {
            return json_encode((object) $positions, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 255;
    }

    private static function isExactDecimal(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $value) === 1);
    }
}
