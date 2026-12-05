<?php

namespace App\Modules\SettingsVat\Domain;

use RuntimeException;

enum VatSourceTable: string
{
    case Configuration = 'plenty_country_vat';
    case PostingAccount = 'plenty_accounting_posting_accounts';

    public function width(): int
    {
        return $this === self::Configuration ? 30 : 10;
    }

    /** @return array<int, string> One-based verified positions. */
    private function columns(): array
    {
        return match ($this) {
            self::Configuration => [1 => 'source_id', 2 => 'country_source_id', 5 => 'location_source_id', 10 => 'margin_scheme'],
            self::PostingAccount => [
                1 => 'source_id', 2 => 'location_source_id', 3 => 'type', 4 => 'position',
                5 => 'subtype', 6 => 'name', 7 => 'account',
            ],
        };
    }

    public function sourceKey(mixed $row): ?string
    {
        $id = is_array($row) ? self::integer($row[0] ?? null, minimum: 1) : null;

        return $id === null ? null : (string) $id;
    }

    /** @param list<scalar|null> $row */
    public function fields(array $row): array
    {
        $fields = [];
        foreach ($this->columns() as $position => $name) {
            $value = $row[$position - 1];
            $fields[$name] = match ($name) {
                'source_id', 'location_source_id' => self::integer($value, 1),
                'country_source_id' => self::integer($value),
                'position' => self::integer($value, PHP_INT_MIN),
                default => self::text($value),
            };
        }

        return $fields;
    }

    /** @param list<scalar|null> $row */
    public function retainedPositions(array $row): string
    {
        $positions = array_combine(range(1, $this->width()), array_slice($row, 0, $this->width()));
        $unverified = array_diff_key($positions, $this->columns());
        $previous = ini_set('serialize_precision', '-1');
        if ($previous === false) {
            throw new RuntimeException('VAT import requires round-trip JSON precision.');
        }

        try {
            return json_encode((object) $unverified, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public static function integer(mixed $value, int $minimum = 0): ?int
    {
        if (is_int($value)) {
            return $value >= $minimum ? $value : null;
        }
        if (! is_string($value) || preg_match('/\A-?[0-9]+\z/', $value) !== 1) {
            return null;
        }

        $negative = str_starts_with($value, '-');
        $digits = ltrim($value, '-0');
        $canonical = $digits === '' ? '0' : ($negative ? '-' : '').$digits;
        $number = (int) $canonical;

        return (string) $number === $canonical && $number >= $minimum ? $number : null;
    }

    public static function text(mixed $value): ?string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 255 ? $value : null;
    }
}
