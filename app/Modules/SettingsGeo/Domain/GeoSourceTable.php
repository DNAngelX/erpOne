<?php

namespace App\Modules\SettingsGeo\Domain;

use JsonException;

enum GeoSourceTable: string
{
    case Country = 'plenty_shipping_country';
    case Currency = 'plenty_currency';
    case CountryName = 'plenty_shipping_country_name';
    case CountryState = 'plenty_shipping_country_state';
    case CurrencyName = 'plenty_currency_name';
    case CurrencyCountry = 'plenty_currency_country_relation';
    case RegionalLanguage = 'plenty_regional_language';

    public function width(): int
    {
        return match ($this) {
            self::Country => 11,
            self::Currency, self::CountryState => 5,
            self::CurrencyCountry => 3,
            self::CountryName, self::CurrencyName, self::RegionalLanguage => 4,
        };
    }

    /** @return array<int, string> Confirmed positions suitable for the local projection. */
    private function columns(): array
    {
        return match ($this) {
            self::Country => [
                1 => 'country_source_id',
                2 => 'name',
                3 => 'shipping_destination_source_id',
                5 => 'storehouse_source_id',
                6 => 'iso_code_2',
                7 => 'iso_code_3',
                8 => 'language',
                11 => 'is_country_state_mandatory',
            ],
            self::Currency => [1 => 'currency_code', 2 => 'html_sign', 3 => 'unicode_sign'],
            self::CountryName => [2 => 'country_source_id', 3 => 'language', 4 => 'name'],
            self::CountryState => [2 => 'country_source_id'],
            self::CurrencyName => [2 => 'currency_code', 3 => 'language', 4 => 'name'],
            self::CurrencyCountry => [2 => 'currency_code', 3 => 'country_source_id'],
            self::RegionalLanguage => [],
        };
    }

    /** @param list<scalar|null> $row */
    public function sourceKey(array $row): ?string
    {
        try {
            $encoded = PositionalJson::encode($row);
        } catch (JsonException) {
            return null;
        }

        $fields = $this->project($row);
        foreach ($fields as $name => $value) {
            $valid = match ($name) {
                'country_source_id', 'storehouse_source_id' => is_int($value),
                'shipping_destination_source_id', 'is_country_state_mandatory' => $value === null || is_int($value),
                'currency_code' => is_string($value) && preg_match('/\A[A-Z]{3}\z/', $value) === 1,
                'language' => is_string($value) && ($this === self::Country || $value !== ''),
                default => is_string($value),
            };

            if (! $valid) {
                return null;
            }
        }

        return match ($this) {
            self::Country => self::key($fields['country_source_id']),
            self::Currency => self::key($fields['currency_code']),
            self::CountryName => self::key($fields['country_source_id'], $fields['language']),
            self::CurrencyName => self::key($fields['currency_code'], $fields['language']),
            self::CurrencyCountry => self::key($fields['currency_code'], $fields['country_source_id']),
            self::CountryState, self::RegionalLanguage => hash('sha256', $encoded),
        };
    }

    public function keyFromPartialRow(mixed $row): ?string
    {
        $id = is_array($row) ? ($row[0] ?? null) : null;

        return $this === self::Country && is_int($id) ? self::key($id) : null;
    }

    public static function key(int|string ...$parts): string
    {
        return hash('sha256', serialize($parts));
    }

    /**
     * @param  list<scalar|null>  $row
     * @return array<string, scalar|null>
     */
    public function project(array $row): array
    {
        $fields = [];
        foreach ($this->columns() as $position => $name) {
            $fields[$name] = $row[$position - 1];
        }

        return $fields;
    }

    /**
     * @param  list<scalar|null>  $row
     * @return array<int, scalar|null>
     */
    public function retainedPositions(array $row): array
    {
        return array_diff_key(array_combine(range(1, $this->width()), $row), $this->columns());
    }
}
