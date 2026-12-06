<?php

namespace App\Modules\PimAttributes\Domain;

use RuntimeException;

enum AttributeSourceTable: string
{
    case Definition = 'plenty_attribute2';
    case Translation = 'plenty_attribute2_lang';
    case Variation = 'plenty_attribute2_item_variation';
    case ItemValue = 'plenty_attribute2_item_value';

    private const OPTION_COLUMNS = [
        'amazon_attribute' => 8,
        'fruugo_attribute' => 9,
        'la_redoute_attribute' => 19,
    ];

    private const SELECTION_TYPE_COLUMN = 18;

    public function width(): int
    {
        return match ($this) {
            self::Definition => 21,
            self::Translation => 3,
            self::Variation => 6,
            self::ItemValue => 5,
        };
    }

    public function isArchiveOnly(): bool
    {
        return $this === self::Variation || $this === self::ItemValue;
    }

    public function sourceKey(mixed $row): ?string
    {
        if (! is_array($row) || ! array_is_list($row)) {
            return null;
        }

        $id = self::sourceId($row[0] ?? null);
        if ($id === null || $this !== self::Translation) {
            return $id;
        }

        $language = $row[1] ?? null;
        if (! self::isText($language) || $language === '' || mb_strlen($language, 'UTF-8') > 255) {
            return null;
        }

        return json_encode([$id, $language], JSON_THROW_ON_ERROR);
    }

    public static function sourceId(mixed $value): ?string
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A-?[0-9]+\z/', (string) $value) !== 1) {
            return null;
        }

        $text = (string) $value;
        $negative = str_starts_with($text, '-');
        $digits = ltrim($negative ? substr($text, 1) : $text, '0');
        if (strlen($digits) > 20) {
            return null;
        }

        return $digits === '' ? '0' : ($negative ? '-' : '').$digits;
    }

    /** @param list<scalar|null> $row */
    public function hasValidFields(array $row): bool
    {
        if ($this === self::Translation) {
            return self::isText($row[2]);
        }

        return self::isText($row[1])
            && self::integerPosition($row[3]) !== null
            && self::hasValidOptions($row)
            && self::isText($row[self::SELECTION_TYPE_COLUMN - 1])
            && json_encode($row) !== false;
    }

    /**
     * @param  list<scalar|null>  $row
     * @return array{backend_name: string, position: int, amazon_attribute: string, fruugo_attribute: string, la_redoute_attribute: string, type_of_selection_in_online_store: string}
     */
    public static function definitionFields(array $row): array
    {
        return [
            'backend_name' => $row[1],
            'position' => self::integerPosition($row[3]),
            'amazon_attribute' => $row[self::OPTION_COLUMNS['amazon_attribute'] - 1],
            'fruugo_attribute' => $row[self::OPTION_COLUMNS['fruugo_attribute'] - 1],
            'la_redoute_attribute' => $row[self::OPTION_COLUMNS['la_redoute_attribute'] - 1],
            'type_of_selection_in_online_store' => $row[self::SELECTION_TYPE_COLUMN - 1],
        ];
    }

    /** @param list<scalar|null> $row */
    public static function retainedPositions(array $row): string
    {
        $positions = array_combine(range(1, self::Definition->width()), $row);
        unset($positions[1], $positions[2], $positions[4], $positions[self::SELECTION_TYPE_COLUMN]);
        $positions = array_diff_key($positions, array_flip(self::OPTION_COLUMNS));

        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false) {
            throw new RuntimeException('Attribute import requires round-trip JSON precision.');
        }

        try {
            return json_encode((object) $positions, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    /** @param list<scalar|null> $row */
    private static function hasValidOptions(array $row): bool
    {
        foreach (self::OPTION_COLUMNS as $position) {
            if (! self::isText($row[$position - 1])) {
                return false;
            }
        }

        return true;
    }

    private static function integerPosition(mixed $value): ?int
    {
        $digits = self::sourceId($value);
        $integer = (int) $digits;

        return (string) $integer === $digits ? $integer : null;
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8');
    }
}
