<?php

namespace App\Modules\ExchangeDefinitions\Domain;

enum ExchangeSourceTable: string
{
    case Format = 'plenty_data_exchange_format';
    case Export = 'plenty_export';
    case OutputParameter = 'plenty_export_output_params';
    case Filter = 'plenty_export_filters';
    case FormatSetting = 'plenty_export_format_settings';
    case ApiFilter = 'plenty_api_filter';

    public function width(): int
    {
        return match ($this) {
            self::Format, self::Export => 9,
            self::OutputParameter, self::Filter, self::FormatSetting => 6,
            self::ApiFilter => 15,
        };
    }

    public function hasExportParent(): bool
    {
        return match ($this) {
            self::OutputParameter, self::Filter, self::FormatSetting => true,
            default => false,
        };
    }

    /** @return list<scalar|null>|null */
    public function recognizedRow(mixed $row): ?array
    {
        if (! is_array($row) || ! array_is_list($row) || count($row) !== $this->width()) {
            return null;
        }
        foreach ($row as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return null;
            }
        }

        return $row;
    }
}
